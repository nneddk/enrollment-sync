import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError, applyPreview, createPreview, getRows, rejectsUrl } from './api.ts'

const fetchMock = vi.fn<typeof fetch>()

beforeEach(() => {
  vi.stubGlobal('fetch', fetchMock)
})

afterEach(() => {
  vi.unstubAllGlobals()
  fetchMock.mockReset()
})

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

describe('createPreview', () => {
  it('uploads the file in the form field "file" and returns the preview', async () => {
    const preview = { id: 'a'.repeat(32), fileName: 'enrolments.csv', total: 1 }
    fetchMock.mockResolvedValue(jsonResponse(preview, 201))
    const file = new File(['email\n'], 'enrolments.csv', { type: 'text/csv' })

    await expect(createPreview(file)).resolves.toEqual(preview)

    const [url, init] = fetchMock.mock.calls[0]
    expect(url).toBe('/api/previews')
    expect(init?.method).toBe('POST')
    expect((init?.body as FormData).get('file')).toBe(file)
  })
})

describe('getRows', () => {
  it('sends the filters and the page', async () => {
    fetchMock.mockResolvedValue(jsonResponse({ rows: [], page: 2, pageSize: 50, total: 60, pages: 2 }))

    await getRows('abc', { action: 'skip', reason: 'invalid_email', page: 2 })

    expect(fetchMock).toHaveBeenCalledWith('/api/previews/abc/rows?action=skip&reason=invalid_email&page=2', undefined)
  })

  it('sends an empty filter as an empty value, which matches every row', async () => {
    fetchMock.mockResolvedValue(jsonResponse({ rows: [], page: 1, pageSize: 50, total: 0, pages: 1 }))

    await getRows('abc', { action: '', reason: '', page: 1 })

    expect(fetchMock.mock.calls[0][0]).toBe('/api/previews/abc/rows?action=&reason=&page=1')
  })

  it('encodes the preview id', async () => {
    fetchMock.mockResolvedValue(jsonResponse({ rows: [], page: 1, pageSize: 50, total: 0, pages: 1 }))

    await getRows('../x', { action: '', reason: '', page: 1 })

    expect(fetchMock.mock.calls[0][0]).toBe('/api/previews/..%2Fx/rows?action=&reason=&page=1')
  })
})

describe('applyPreview', () => {
  it('sends the plan hash as JSON and returns the counts', async () => {
    const result = { counts: { create: 32 }, planHash: 'f'.repeat(64) }
    fetchMock.mockResolvedValue(jsonResponse(result))

    await expect(applyPreview('abc', 'f'.repeat(64))).resolves.toEqual(result)

    expect(fetchMock).toHaveBeenCalledWith('/api/previews/abc/apply', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ planHash: 'f'.repeat(64) }),
    })
  })
})

describe('rejectsUrl', () => {
  it('points at the preview rejects.csv', () => {
    expect(rejectsUrl('abc')).toBe('/api/previews/abc/rejects.csv')
  })
})

describe('errors', () => {
  it("gives the API's own message and status", async () => {
    fetchMock.mockResolvedValue(jsonResponse({ error: 'The import has changed since it was previewed.' }, 409))

    const error = await applyPreview('abc', 'x').catch((e: unknown) => e)

    expect(error).toBeInstanceOf(ApiError)
    expect(error).toMatchObject({ message: 'The import has changed since it was previewed.', status: 409 })
  })

  it('describes an error response that is not JSON', async () => {
    fetchMock.mockResolvedValue(new Response('<html>Bad Gateway</html>', { status: 502, statusText: 'Bad Gateway' }))

    await expect(getRows('abc', { action: '', reason: '', page: 1 })).rejects.toMatchObject({
      message: 'The server answered 502 Bad Gateway.',
      status: 502,
    })
  })

  it('describes an error response without a status text', async () => {
    fetchMock.mockResolvedValue(new Response('', { status: 500 }))

    await expect(getRows('abc', { action: '', reason: '', page: 1 })).rejects.toMatchObject({
      message: 'The server answered 500.',
      status: 500,
    })
  })

  it('says when the server cannot be reached', async () => {
    fetchMock.mockRejectedValue(new TypeError('fetch failed'))

    await expect(createPreview(new File([''], 'a.csv'))).rejects.toMatchObject({
      message: "Can't reach the server. Check that it is running, then try again.",
      status: 0,
    })
  })

  it('refuses a successful answer that is not JSON', async () => {
    fetchMock.mockResolvedValue(new Response('<html></html>', { status: 200 }))

    await expect(getRows('abc', { action: '', reason: '', page: 1 })).rejects.toMatchObject({
      message: "The server's answer wasn't valid JSON.",
    })
  })
})
