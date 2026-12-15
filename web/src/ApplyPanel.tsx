import { useState } from 'react'
import {
  ACTIONS,
  ApiError,
  PLAN_CHANGED,
  applyPreview,
  messageOf,
  rejectsUrl,
  type ApplyResult,
  type Preview,
} from './api.ts'

interface Props {
  preview: Preview
}

function ApplyPanel({ preview }: Props) {
  const [applying, setApplying] = useState(false)
  const [result, setResult] = useState<ApplyResult | null>(null)
  const [planChanged, setPlanChanged] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function apply() {
    setApplying(true)
    setError(null)
    try {
      setResult(await applyPreview(preview.id, preview.planHash))
    } catch (e) {
      // The file or the database changed after the preview, so the plan isn't the one the user
      // saw (D20). Applying this preview again would only fail the same way.
      if (e instanceof ApiError && e.status === PLAN_CHANGED) {
        setPlanChanged(true)
      } else {
        setError(messageOf(e))
      }
    } finally {
      setApplying(false)
    }
  }

  const rejected = preview.counts.skip + preview.counts.conflict

  return (
    <div className="apply">
      {result === null && !planChanged && (
        <p>
          Nothing has been written to the database yet.{' '}
          <button type="button" disabled={applying} onClick={apply}>
            {applying ? 'Applying…' : 'Apply import'}
          </button>
        </p>
      )}
      {planChanged && (
        <p role="alert" className="error">
          Nothing was applied: the data has changed since this preview. Preview the file again, then apply the new
          preview.
        </p>
      )}
      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}
      {result && (
        <section className="result" aria-label="Import result">
          <h3>Import applied</h3>
          <ul>
            {ACTIONS.map((action) => (
              <li key={action}>
                {action}: {result.counts[action]}
              </li>
            ))}
          </ul>
        </section>
      )}
      {rejected > 0 && (
        <p>
          <a href={rejectsUrl(preview.id)} download>
            Download rejects.csv
          </a>{' '}
          ({rejected} rows not applied: every skip and conflict)
        </p>
      )}
    </div>
  )
}

export default ApplyPanel
