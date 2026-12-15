// Typed client for the PHP API (src/Http). The types mirror its JSON responses.

export const ACTIONS = ['create', 'update', 'unchanged', 'skip', 'conflict'] as const
export type Action = (typeof ACTIONS)[number]

export const REASONS = [
  'ok',
  'invalid_email',
  'missing_field',
  'bad_date',
  'ends_before_start',
  'duplicate_in_file',
  'stale_source',
  'role_conflict_in_file',
] as const
export type Reason = (typeof REASONS)[number]

/** POST /api/previews */
export interface Preview {
  id: string
  fileName: string
  /** Sent back with apply, which refuses if the plan has changed since (D20). */
  planHash: string
  total: number
  /** Rows per action, every action included. */
  counts: Record<Action, number>
  /** Rows per reason, every reason included. */
  reasons: Record<Reason, number>
}

export interface PreviewRow {
  /** 1-based data row number, header excluded. */
  line: number
  action: Action
  reason: Reason
  /** Every validation problem, in the brief's order (D7). */
  problems: string[]
  /** For an update, the stored columns it changes (D18). */
  changedFields: string[]
  /** The row's values after normalising. */
  email: string
  firstName: string
  lastName: string
  courseCode: string
  role: string
  status: string
  /** UTC, ISO 8601; null if the value isn't a valid date. */
  startsAt: string | null
  endsAt: string | null
  sourceUpdatedAt: string | null
}

/** GET /api/previews/{id}/rows */
export interface RowsPage {
  rows: PreviewRow[]
  page: number
  pageSize: number
  /** Rows matching the filters, on every page. */
  total: number
  pages: number
}

/** An empty action or reason matches every row. */
export interface RowFilters {
  action: Action | ''
  reason: Reason | ''
  page: number
}

/** POST /api/previews/{id}/apply */
export interface ApplyResult {
  counts: Record<Action, number>
  planHash: string
}

/** Anything that stops a call: the message can be shown to the user as it is. */
export class ApiError extends Error {
  /** The HTTP status, or 0 if the server couldn't be reached. */
  readonly status: number

  constructor(message: string, status: number) {
    super(message)
    this.name = 'ApiError'
    this.status = status
  }
}

/** A message for the user about any error a call can throw. */
export function messageOf(error: unknown): string {
  return error instanceof ApiError ? error.message : 'Something went wrong. Try again.'
}

/** The status the API answers with when a file's plan has changed since its preview (D20). */
export const PLAN_CHANGED = 409

export function createPreview(file: File): Promise<Preview> {
  const form = new FormData()
  form.append('file', file)
  return call<Preview>('/api/previews', { method: 'POST', body: form })
}

export function getRows(previewId: string, filters: RowFilters): Promise<RowsPage> {
  const query = new URLSearchParams({
    action: filters.action,
    reason: filters.reason,
    page: String(filters.page),
  })
  return call<RowsPage>(`${previewPath(previewId)}/rows?${query}`)
}

export function applyPreview(previewId: string, planHash: string): Promise<ApplyResult> {
  return call<ApplyResult>(`${previewPath(previewId)}/apply`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ planHash }),
  })
}

/** For a download link: the browser fetches the file itself. */
export function rejectsUrl(previewId: string): string {
  return `${previewPath(previewId)}/rejects.csv`
}

function previewPath(previewId: string): string {
  return `/api/previews/${encodeURIComponent(previewId)}`
}

async function call<T>(url: string, init?: RequestInit): Promise<T> {
  let response: Response
  try {
    response = await fetch(url, init)
  } catch {
    throw new ApiError("Can't reach the server. Check that it is running, then try again.", 0)
  }

  // Every API response is JSON, errors included ({"error": "..."}). Anything else came from
  // somewhere in between, such as the dev server's proxy when the API is down.
  const body: unknown = await response.json().catch(() => null)
  if (!response.ok) {
    const status = `${response.status} ${response.statusText}`.trim()
    throw new ApiError(errorMessage(body) ?? `The server answered ${status}.`, response.status)
  }
  if (body === null) {
    throw new ApiError("The server's answer wasn't valid JSON.", response.status)
  }

  // The shape is the API's contract, mirrored by the types above, so it isn't checked field by field.
  return body as T
}

function errorMessage(body: unknown): string | null {
  if (typeof body === 'object' && body !== null && 'error' in body && typeof body.error === 'string') {
    return body.error
  }
  return null
}
