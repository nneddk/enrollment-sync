import { useState, type FormEvent } from 'react'
import { createPreview, messageOf, type Preview } from './api.ts'

interface Props {
  onPreview: (preview: Preview) => void
}

function UploadForm({ onPreview }: Props) {
  const [file, setFile] = useState<File | null>(null)
  const [uploading, setUploading] = useState(false)
  const [error, setError] = useState<string | null>(null)

  async function upload(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (file === null) {
      return
    }
    setUploading(true)
    setError(null)
    try {
      onPreview(await createPreview(file))
    } catch (e) {
      setError(messageOf(e))
    } finally {
      setUploading(false)
    }
  }

  return (
    <form className="upload" onSubmit={upload}>
      <label>
        CSV file{' '}
        <input type="file" accept=".csv,text/csv" onChange={(e) => setFile(e.target.files?.[0] ?? null)} />
      </label>{' '}
      <button type="submit" disabled={file === null || uploading}>
        {uploading ? 'Checking the file…' : 'Preview'}
      </button>
      {error && (
        <p role="alert" className="error">
          {error}
        </p>
      )}
    </form>
  )
}

export default UploadForm
