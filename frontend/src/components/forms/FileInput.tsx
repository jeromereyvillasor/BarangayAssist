import { useEffect, useId, useRef, useState } from 'react'
import { formatFileSize } from '../../utils/format'
import { cn } from '../../utils/cn'

interface FileInputProps {
  label: string
  hint?: string
  error?: string
  accept: string
  value: File | null
  onChange: (file: File | null) => void
}

/** Optional single-image picker with a local preview. Nothing is uploaded until the form is submitted. */
export function FileInput({ label, hint, error, accept, value, onChange }: FileInputProps) {
  const id = useId()
  const inputRef = useRef<HTMLInputElement>(null)
  // The object URL is created when a file is picked; the effect cleanup revokes it
  // when it is replaced or when the component unmounts.
  const [preview, setPreview] = useState<{ file: File; url: string } | null>(null)

  useEffect(() => {
    if (!preview) return
    return () => URL.revokeObjectURL(preview.url)
  }, [preview])

  function select(file: File | null) {
    setPreview(file ? { file, url: URL.createObjectURL(file) } : null)
    onChange(file)
  }

  function clear() {
    select(null)
    if (inputRef.current) inputRef.current.value = ''
  }

  // The parent may reset the form; only show a preview that belongs to the current value.
  const previewUrl = preview && preview.file === value ? preview.url : null

  const describedBy = [hint && `${id}-hint`, error && `${id}-error`].filter(Boolean).join(' ') || undefined

  return (
    <div className="flex flex-col gap-1.5">
      <label htmlFor={id} className="text-label text-ink">
        {label}
        <span className="ml-1.5 font-normal text-ink-muted">(optional)</span>
      </label>

      <div className={cn('flex flex-col gap-3 rounded-md border border-dashed bg-surface p-4 sm:flex-row sm:items-center', error ? 'border-danger' : 'border-line-strong')}>
        {value && previewUrl ? (
          <img src={previewUrl} alt="Selected photo preview" className="h-24 w-32 shrink-0 rounded-sm border border-line object-cover" />
        ) : null}
        <div className="min-w-0 flex-1 text-sm">
          {value ? (
            <>
              <p className="truncate font-medium">{value.name}</p>
              <p className="text-ink-muted">{formatFileSize(value.size)}</p>
            </>
          ) : (
            <p className="text-ink-muted">No photo selected.</p>
          )}
        </div>
        <div className="flex gap-2">
          <input
            ref={inputRef}
            id={id}
            type="file"
            accept={accept}
            aria-invalid={Boolean(error)}
            aria-describedby={describedBy}
            className="sr-only"
            onChange={(e) => select(e.target.files?.[0] ?? null)}
          />
          <label
            htmlFor={id}
            className="inline-flex h-8 cursor-pointer items-center rounded-md border border-line-strong bg-surface px-3 text-[13px] font-medium text-ink hover:border-brand hover:text-brand has-focus-visible:outline-2"
          >
            {value ? 'Choose another' : 'Choose photo'}
          </label>
          {value && (
            <button type="button" onClick={clear} className="h-8 rounded-md px-3 text-[13px] font-medium text-brand hover:bg-brand-soft">
              Remove
            </button>
          )}
        </div>
      </div>

      {hint && !error && (
        <p id={`${id}-hint`} className="text-[13px] text-ink-muted">
          {hint}
        </p>
      )}
      {error && (
        <p id={`${id}-error`} className="text-[13px] text-danger">
          {error}
        </p>
      )}
    </div>
  )
}
