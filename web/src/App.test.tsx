import { cleanup, fireEvent, render, screen, within } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { Preview, PreviewRow, RowsPage } from './api.ts'
import App from './App.tsx'

const PREVIEW: Preview = {
  id: 'a'.repeat(32),
  fileName: 'enrolments.csv',
  planHash: 'f'.repeat(64),
  total: 36,
  counts: { create: 31, update: 1, unchanged: 0, skip: 2, conflict: 2 },
  reasons: {
    ok: 32,
    invalid_email: 1,
    missing_field: 1,
    bad_date: 0,
    ends_before_start: 0,
    duplicate_in_file: 0,
    stale_source: 0,
    role_conflict_in_file: 2,
  },
}

const ROWS_URL = `/api/previews/${PREVIEW.id}/rows`

function row(line: number, changes: Partial<PreviewRow> = {}): PreviewRow {
  return {
    line,
    action: 'create',
    reason: 'ok',
    problems: [],
    changedFields: [],
    email: `user${line}@example.com`,
    firstName: 'Ana',
    lastName: 'Lee',
    courseCode: 'CS101',
    role: 'student',
    status: 'active',
    startsAt: '2026-03-01T20:00:00Z',
    endsAt: '2026-11-02T04:00:00Z',
    sourceUpdatedAt: '2026-02-01T19:00:00Z',
    ...changes,
  }
}

function rowsPage(rows: PreviewRow[], page = 1, pages = 1): RowsPage {
  return { rows, page, pageSize: 50, total: rows.length, pages }
}

function json(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

const fetchMock = vi.fn<typeof fetch>()

/** Answers the upload with PREVIEW, and each rows request with what `rows` gives for its URL. */
function serve(rows: (url: string) => Response | Promise<Response>) {
  fetchMock.mockImplementation(async (input) =>
    String(input) === '/api/previews' ? json(PREVIEW, 201) : rows(String(input)),
  )
}

/** The URLs of every rows request so far. */
function rowsRequests(): string[] {
  return fetchMock.mock.calls.map(([input]) => String(input)).filter((url) => url.startsWith(ROWS_URL))
}

async function uploadFile() {
  render(<App />)
  fireEvent.change(screen.getByLabelText('CSV file'), {
    target: { files: [new File(['email\n'], 'enrolments.csv', { type: 'text/csv' })] },
  })
  fireEvent.click(screen.getByRole('button', { name: 'Preview' }))
  await screen.findByRole('heading', { name: 'Preview of enrolments.csv' })
}

beforeEach(() => {
  vi.stubGlobal('fetch', fetchMock)
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  fetchMock.mockReset()
})

describe('upload', () => {
  it('uploads the file, then shows the counts and the first page of rows', async () => {
    serve(() => json(rowsPage([row(1), row(2)])))

    await uploadFile()

    expect(fetchMock.mock.calls[0][0]).toBe('/api/previews')
    expect(rowsRequests()).toEqual([`${ROWS_URL}?action=&reason=&page=1`])
    expect(screen.getByRole('button', { name: 'skip 2' })).toBeDefined()
    expect(await screen.findByText('user2@example.com')).toBeDefined()
    expect(screen.getByText('Page 1 of 1 (2 rows)')).toBeDefined()
    expect(screen.getByRole('button', { name: 'Apply import' })).toBeDefined()
  })

  it('shows that the file is being checked, then the error if the API refuses it', async () => {
    let answer: (response: Response) => void = () => {}
    fetchMock.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    render(<App />)
    fireEvent.change(screen.getByLabelText('CSV file'), { target: { files: [new File([''], 'bad.csv')] } })

    fireEvent.click(screen.getByRole('button', { name: 'Preview' }))

    const button = screen.getByRole<HTMLButtonElement>('button', { name: 'Checking the file…' })
    expect(button.disabled).toBe(true)
    answer(json({ error: 'Missing required column(s): role' }, 422))
    expect((await screen.findByRole('alert')).textContent).toBe('Missing required column(s): role')
    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Preview' }).disabled).toBe(false)
  })
})

describe('filters', () => {
  it('shows the rows with an action when its count is clicked', async () => {
    serve((url) =>
      json(
        url.includes('action=skip')
          ? rowsPage([row(5, { action: 'skip', reason: 'invalid_email', problems: ['email "x" is not valid'] })])
          : rowsPage([row(1)]),
      ),
    )
    await uploadFile()

    fireEvent.click(screen.getByRole('button', { name: 'skip 2' }))

    expect(await screen.findByText('email "x" is not valid')).toBeDefined()
    expect(rowsRequests().at(-1)).toBe(`${ROWS_URL}?action=skip&reason=&page=1`)
    expect(screen.getByRole('button', { name: 'skip 2' }).getAttribute('aria-pressed')).toBe('true')
  })

  it('combines the action and reason filters', async () => {
    serve(() => json(rowsPage([row(1)])))
    await uploadFile()

    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'invalid_email' } })
    fireEvent.change(screen.getByLabelText('Action'), { target: { value: 'skip' } })

    await screen.findByText('user1@example.com')
    expect(rowsRequests().slice(1)).toEqual([
      `${ROWS_URL}?action=&reason=invalid_email&page=1`,
      `${ROWS_URL}?action=skip&reason=invalid_email&page=1`,
    ])
  })

  it('goes back to the first page when a filter changes', async () => {
    serve((url) => json(rowsPage([row(1)], Number(new URL(url, 'http://x').searchParams.get('page')), 3)))
    await uploadFile()
    fireEvent.click(await screen.findByRole('button', { name: 'Next' }))
    await screen.findByText('Page 2 of 3 (1 rows)')

    fireEvent.change(screen.getByLabelText('Reason'), { target: { value: 'stale_source' } })

    await screen.findByText('Page 1 of 3 (1 rows)')
    expect(rowsRequests().at(-1)).toBe(`${ROWS_URL}?action=&reason=stale_source&page=1`)
  })

  it('shows only the answer to the latest filters, even when an older one arrives last', async () => {
    let answerSkips: (response: Response) => void = () => {}
    serve((url) => {
      if (url.includes('action=skip')) {
        return new Promise((resolve) => (answerSkips = resolve))
      }
      if (url.includes('action=conflict')) {
        return json(rowsPage([row(15, { action: 'conflict', reason: 'role_conflict_in_file' })]))
      }
      return json(rowsPage([row(1)]))
    })
    await uploadFile()
    await screen.findByText('user1@example.com')

    fireEvent.click(screen.getByRole('button', { name: 'skip 2' }))
    fireEvent.click(screen.getByRole('button', { name: 'conflict 2' }))
    await screen.findByText('user15@example.com')
    answerSkips(json(rowsPage([row(5, { action: 'skip', reason: 'invalid_email' })])))
    await new Promise((resolve) => setTimeout(resolve, 0))

    expect(screen.queryByText('user5@example.com')).toBeNull()
    expect(screen.getByText('user15@example.com')).toBeDefined()
  })
})

describe('rows', () => {
  it('pages forwards and back', async () => {
    serve((url) => json(rowsPage([row(1)], Number(new URL(url, 'http://x').searchParams.get('page')), 3)))
    await uploadFile()
    const previous = await screen.findByRole<HTMLButtonElement>('button', { name: 'Previous' })
    expect(previous.disabled).toBe(true)

    fireEvent.click(screen.getByRole('button', { name: 'Next' }))
    await screen.findByText('Page 2 of 3 (1 rows)')
    fireEvent.click(screen.getByRole('button', { name: 'Previous' }))
    await screen.findByText('Page 1 of 3 (1 rows)')

    expect(rowsRequests()).toEqual([
      `${ROWS_URL}?action=&reason=&page=1`,
      `${ROWS_URL}?action=&reason=&page=2`,
      `${ROWS_URL}?action=&reason=&page=1`,
    ])
  })

  it('shows what an update changes and every problem of a row that failed validation', async () => {
    serve(() =>
      json(
        rowsPage([
          row(3, { action: 'update', changedFields: ['role', 'status'] }),
          row(10, {
            action: 'skip',
            reason: 'missing_field',
            problems: ['last_name is empty', 'role "tutor" is not one of student, teacher, assistant'],
          }),
        ]),
      ),
    )

    await uploadFile()

    const update = (await screen.findByText('user3@example.com')).closest('tr')!
    expect(within(update).getByText('Changed: role, status')).toBeDefined()
    const skip = screen.getByText('user10@example.com').closest('tr')!
    expect(
      within(skip).getByText('last_name is empty; role "tutor" is not one of student, teacher, assistant'),
    ).toBeDefined()
  })

  it('says when no rows match the filters', async () => {
    serve(() => json(rowsPage([])))

    await uploadFile()

    expect(await screen.findByText('No rows match these filters.')).toBeDefined()
  })

  it('shows a loading message, then the error if the rows cannot be loaded', async () => {
    let answer: (response: Response) => void = () => {}
    serve(() => new Promise((resolve) => (answer = resolve)))

    await uploadFile()
    expect(screen.getByRole('status').textContent).toBe('Loading rows…')
    answer(json({ error: 'Something went wrong on the server.' }, 500))

    expect((await screen.findByRole('alert')).textContent).toBe('Something went wrong on the server.')
    expect(screen.queryByRole('status')).toBeNull()
  })
})
