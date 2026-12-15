import { useState } from 'react'
import type { Preview } from './api.ts'
import PreviewPanel from './PreviewPanel.tsx'
import UploadForm from './UploadForm.tsx'

function App() {
  const [preview, setPreview] = useState<Preview | null>(null)

  return (
    <main>
      <h1>Enrolment sync</h1>
      <UploadForm onPreview={setPreview} />
      {/* A new preview starts with its own filters: the key gives it a fresh panel. */}
      {preview && <PreviewPanel key={preview.id} preview={preview} />}
    </main>
  )
}

export default App
