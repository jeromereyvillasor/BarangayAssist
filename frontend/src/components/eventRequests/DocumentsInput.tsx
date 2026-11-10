import { useId, useRef } from 'react'
import { cn } from '../../utils/cn'
import { formatFileSize } from '../../utils/format'
import { EVENT_RULES } from './eventRequestRules'

interface DocumentsInputProps {
  files: File[]
  onChange: (files: File[]) => void
  /** Documents already attached to the request (updates only). */
  existingCount?: number
  error?: string
}

/** Optional supporting documents (up to 3 in total, JPG, PNG, WebP, or PDF, 5 MB each). Nothing is uploaded until the form is sent. */
export function DocumentsInput({ files, onChange, existingCount = 0, error }: DocumentsInputProps) {
  const id = useId()
  const inputRef = useRef<HTMLInputElement>(null)
  const remaining = EVENT_RULES.maxDocuments - existingCount - files.length
  const describedBy = `${id}-hint${error ? ` ${id}-error` : ''}`

  function add(list: FileList | null) {
    if (list) onChange([...files, ...Array.from(list)])
    if (inputRef.current) inputRef.current.value = ''
  }

  return (
    <div className="flex flex-col gap-1.5">
      <label htmlFor={id} className="text-label text-ink">
        Supporting documents
        <span className="ml-1.5 font-normal text-ink-muted">(optional)</span>
      </label>

      <div className={cn('rounded-md border border-dashed bg-surface p-4', error ? 'border-danger' : 'border-line-strong')}>
        {files.length === 0 ? (
          <p className="text-sm text-ink-muted">No documents selected.</p>
        ) : (
          <ul className="divide-y divide-line text-sm">
            {files.map((file, index) => (
              <li key={`${file.name}-${index}`} className="flex items-center justify-between gap-3 py-2 first:pt-0 last:pb-0">
                <div className="min-w-0">
                  <p className="truncate font-medium">{file.name}</p>
                  <p className="text-xs text-ink-muted">
                    {file.type === 'application/pdf' ? 'PDF' : 'Image'} · {formatFileSize(file.size)}
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => onChange(files.filter((_, i) => i !== index))}
                  className="h-8 shrink-0 rounded-md px-3 text-[13px] font-medium text-brand hover:bg-brand-soft"
                  aria-label={`Remove ${file.name}`}
                >
                  Remove
                </button>
              </li>
            ))}
          </ul>
        )}

        <div className="mt-3">
          <input
            ref={inputRef}
            id={id}
            type="file"
            multiple
            accept={EVENT_RULES.documentTypes.join(',')}
            aria-invalid={Boolean(error)}
            aria-describedby={describedBy}
            className="sr-only"
            disabled={remaining <= 0}
            onChange={(e) => add(e.target.files)}
          />
          <label
            htmlFor={id}
            className={cn(
              'inline-flex h-8 items-center rounded-md border border-line-strong bg-surface px-3 text-[13px] font-medium text-ink has-focus-visible:outline-2',
              remaining > 0 ? 'cursor-pointer hover:border-brand hover:text-brand' : 'cursor-not-allowed opacity-60',
            )}
          >
            {files.length === 0 ? 'Choose documents' : 'Add another document'}
          </label>
        </div>
      </div>

      <p id={`${id}-hint`} className="text-[13px] text-ink-muted">
        Up to {EVENT_RULES.maxDocuments} files in total{existingCount > 0 ? ` (${existingCount} already attached)` : ''}: JPG, PNG, WebP, or PDF, up to 5 MB each.
        Images are re-saved without hidden data; PDFs with scripts or embedded files are not accepted.
      </p>
      {error && (
        <p id={`${id}-error`} className="text-[13px] text-danger">
          {error}
        </p>
      )}
    </div>
  )
}
