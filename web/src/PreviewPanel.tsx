import { useEffect, useState } from 'react'
import {
  ACTIONS,
  REASONS,
  getRows,
  messageOf,
  type Action,
  type Preview,
  type PreviewRow,
  type Reason,
  type RowFilters,
  type RowsPage,
} from './api.ts'
import ApplyPanel from './ApplyPanel.tsx'

interface Props {
  preview: Preview
}

function PreviewPanel({ preview }: Props) {
  const [filters, setFilters] = useState<RowFilters>({ action: '', reason: '', page: 1 })
  const [rows, setRows] = useState<RowsPage | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  useEffect(() => {
    // Answers can arrive out of order: only the one for the latest filters is shown.
    let latest = true
    setLoading(true)
    setError(null)
    getRows(preview.id, filters).then(
      (page) => {
        if (latest) {
          setRows(page)
          setLoading(false)
        }
      },
      (e: unknown) => {
        if (latest) {
          setError(messageOf(e))
          setLoading(false)
        }
      },
    )
    return () => {
      latest = false
    }
  }, [preview.id, filters])

  // A new filter starts again from the first page.
  const filter = (changes: Partial<RowFilters>) => setFilters({ ...filters, ...changes, page: 1 })
  const goToPage = (page: number) => setFilters({ ...filters, page })

  return (
    <section className="preview">
      <h2>Preview of {preview.fileName}</h2>
      <p>{preview.total} rows.</p>
      <ApplyPanel preview={preview} />

      <ul className="summary" aria-label="Rows by action">
        <li>
          <button type="button" aria-pressed={filters.action === ''} onClick={() => filter({ action: '', reason: '' })}>
            all {preview.total}
          </button>
        </li>
        {ACTIONS.map((action) => (
          <li key={action}>
            <button
              type="button"
              aria-pressed={filters.action === action}
              onClick={() => filter({ action, reason: '' })}
            >
              {action} {preview.counts[action]}
            </button>
          </li>
        ))}
      </ul>

      <div className="filters">
        <label>
          Action{' '}
          <select value={filters.action} onChange={(e) => filter({ action: e.target.value as Action | '' })}>
            <option value="">all</option>
            {ACTIONS.map((action) => (
              <option key={action} value={action}>
                {action} ({preview.counts[action]})
              </option>
            ))}
          </select>
        </label>{' '}
        <label>
          Reason{' '}
          <select value={filters.reason} onChange={(e) => filter({ reason: e.target.value as Reason | '' })}>
            <option value="">all</option>
            {REASONS.map((reason) => (
              <option key={reason} value={reason}>
                {reason} ({preview.reasons[reason]})
              </option>
            ))}
          </select>
        </label>
      </div>

      {loading && <p role="status">Loading rows…</p>}
      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}
      {rows && !error && (
        <>
          <RowsTable rows={rows.rows} />
          <nav className="pager" aria-label="Pages">
            <button type="button" disabled={loading || rows.page <= 1} onClick={() => goToPage(rows.page - 1)}>
              Previous
            </button>{' '}
            Page {rows.page} of {rows.pages} ({rows.total} rows){' '}
            <button type="button" disabled={loading || rows.page >= rows.pages} onClick={() => goToPage(rows.page + 1)}>
              Next
            </button>
          </nav>
        </>
      )}
    </section>
  )
}

function RowsTable({ rows }: { rows: PreviewRow[] }) {
  if (rows.length === 0) {
    return <p>No rows match these filters.</p>
  }

  return (
    <table>
      <thead>
        <tr>
          <th>Line</th>
          <th>Action</th>
          <th>Reason</th>
          <th>Email</th>
          <th>Name</th>
          <th>Course</th>
          <th>Role</th>
          <th>Status</th>
          <th>Details</th>
        </tr>
      </thead>
      <tbody>
        {rows.map((row) => (
          <tr key={row.line}>
            <td>{row.line}</td>
            <td>{row.action}</td>
            <td>{row.reason}</td>
            <td>{row.email}</td>
            <td>
              {row.firstName} {row.lastName}
            </td>
            <td>{row.courseCode}</td>
            <td>{row.role}</td>
            <td>{row.status}</td>
            <td>{details(row)}</td>
          </tr>
        ))}
      </tbody>
    </table>
  )
}

/** What an update changes (D18), or every problem with a row that failed validation (D7). */
function details(row: PreviewRow): string {
  if (row.action === 'update') {
    return `Changed: ${row.changedFields.join(', ')}`
  }
  return row.problems.join('; ')
}

export default PreviewPanel
