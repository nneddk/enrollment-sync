import { cleanup, fireEvent, render, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import type { ApplyResult, Preview } from './api.ts'
import ApplyPanel from './ApplyPanel.tsx'

const PREVIEW: Preview = {
  id: 'b'.repeat(32),
  fileName: 'enrolments.csv',
  planHash: 'e'.repeat(64),
  total: 36,
  counts: { create: 32, update: 0, unchanged: 0, skip: 2, conflict: 2 },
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

const RESULT: ApplyResult = { counts: PREVIEW.counts, planHash: PREVIEW.planHash }

function json(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

const fetchMock = vi.fn<typeof fetch>()

beforeEach(() => {
  vi.stubGlobal('fetch', fetchMock)
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
  fetchMock.mockReset()
})

describe('apply', () => {
  it('applies the preview with its plan hash, disabled while it runs, then shows the result', async () => {
    let answer: (response: Response) => void = () => {}
    fetchMock.mockReturnValue(new Promise((resolve) => (answer = resolve)))
    render(<ApplyPanel preview={PREVIEW} />)

    fireEvent.click(screen.getByRole('button', { name: 'Apply import' }))

    expect(screen.getByRole<HTMLButtonElement>('button', { name: 'Applying…' }).disabled).toBe(true)
    expect(fetchMock).toHaveBeenCalledWith(`/api/previews/${PREVIEW.id}/apply`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ planHash: PREVIEW.planHash }),
    })
    answer(json(RESULT))
    const result = await screen.findByRole('region', { name: 'Import result' })
    expect(Array.from(result.querySelectorAll('li'), (li) => li.textContent)).toEqual([
      'create: 32',
      'update: 0',
      'unchanged: 0',
      'skip: 2',
      'conflict: 2',
    ])
    expect(screen.queryByRole('button')).toBeNull()
    expect(screen.queryByText(/Nothing has been written/)).toBeNull()
  })

  it('tells the user to preview again when the plan has changed since the preview', async () => {
    fetchMock.mockResolvedValue(
      json({ error: 'The import has changed since it was previewed. Preview the file again before applying it.' }, 409),
    )
    render(<ApplyPanel preview={PREVIEW} />)

    fireEvent.click(screen.getByRole('button', { name: 'Apply import' }))

    expect((await screen.findByRole('alert')).textContent).toBe(
      'Nothing was applied: the data has changed since this preview. ' +
        'Preview the file again, then apply the new preview.',
    )
    expect(screen.queryByRole('button')).toBeNull()
  })

  it('shows any other error and lets the user try again', async () => {
    fetchMock.mockResolvedValueOnce(json({ error: 'Something went wrong on the server.' }, 500))
    fetchMock.mockResolvedValueOnce(json(RESULT))
    render(<ApplyPanel preview={PREVIEW} />)

    fireEvent.click(screen.getByRole('button', { name: 'Apply import' }))
    expect((await screen.findByRole('alert')).textContent).toBe('Something went wrong on the server.')
    fireEvent.click(screen.getByRole('button', { name: 'Apply import' }))

    expect(await screen.findByRole('region', { name: 'Import result' })).toBeDefined()
    expect(screen.queryByRole('alert')).toBeNull()
  })
})

describe('rejects.csv', () => {
  it('links to the download, with the number of rows not applied', () => {
    render(<ApplyPanel preview={PREVIEW} />)

    const link = screen.getByRole('link', { name: 'Download rejects.csv' })

    expect(link.getAttribute('href')).toBe(`/api/previews/${PREVIEW.id}/rejects.csv`)
    expect(link.hasAttribute('download')).toBe(true)
    expect(link.parentElement?.textContent).toContain('4 rows not applied')
  })

  it('is still offered after the import is applied', async () => {
    fetchMock.mockResolvedValue(json(RESULT))
    render(<ApplyPanel preview={PREVIEW} />)

    fireEvent.click(screen.getByRole('button', { name: 'Apply import' }))
    await screen.findByRole('region', { name: 'Import result' })

    expect(screen.getByRole('link', { name: 'Download rejects.csv' })).toBeDefined()
  })

  it('is not offered when every row is applied', () => {
    render(<ApplyPanel preview={{ ...PREVIEW, counts: { ...PREVIEW.counts, skip: 0, conflict: 0 } }} />)

    expect(screen.queryByRole('link')).toBeNull()
  })
})
