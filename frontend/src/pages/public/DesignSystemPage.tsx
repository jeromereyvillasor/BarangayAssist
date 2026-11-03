import { useState, type ReactNode } from 'react'
import { Badge } from '../../components/common/Badge'
import { Button } from '../../components/common/Button'
import { Container } from '../../components/common/Container'
import { PageHeader } from '../../components/common/PageHeader'
import { Alert } from '../../components/feedback/Alert'
import { ConfirmDialog } from '../../components/feedback/ConfirmDialog'
import { EmptyState } from '../../components/feedback/EmptyState'
import { Field } from '../../components/forms/Field'
import { Input, Select, Textarea } from '../../components/forms/controls'
import { DataTable } from '../../components/tables/DataTable'
import { toast } from '../../store/toastStore'

/**
 * Development-only reference of the BarangayAssist design system.
 * Registered at /design-system only when running `npm run dev`.
 */

const swatches = [
  ['brand', '#173F35', 'bg-brand'],
  ['brand-soft', '#E7EEEB', 'bg-brand-soft'],
  ['surface', '#FFFFFF', 'bg-surface'],
  ['canvas', '#F7F8F7', 'bg-canvas'],
  ['subtle', '#F0F2F0', 'bg-subtle'],
  ['ink', '#202824', 'bg-ink'],
  ['ink-muted', '#737B75', 'bg-ink-muted'],
  ['line', '#E2E7E3', 'bg-line'],
] as const

const sampleRows = [
  { ref: 'SAMPLE-0001', barangay: 'Sample barangay', status: 'For Review', tone: 'warning' as const },
  { ref: 'SAMPLE-0002', barangay: 'Sample barangay', status: 'Resolved', tone: 'success' as const },
]

function Section({ title, children }: { title: string; children: ReactNode }) {
  return (
    <section className="border-b border-line py-8">
      <h2 className="text-heading mb-4">{title}</h2>
      {children}
    </section>
  )
}

export function DesignSystemPage() {
  const [confirmOpen, setConfirmOpen] = useState(false)

  return (
    <Container className="py-10">
      <PageHeader eyebrow="Development reference" title="Design system" description="Tokens and components shared by every BarangayAssist screen. Sample values on this page are illustrative only." />

      <Section title="Color tokens">
        <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
          {swatches.map(([name, hex, cls]) => (
            <div key={name} className="border border-line bg-surface">
              <div className={`h-14 border-b border-line ${cls}`} />
              <div className="px-3 py-2 text-xs">
                <p className="font-medium">{name}</p>
                <p className="text-ink-muted">{hex}</p>
              </div>
            </div>
          ))}
        </div>
      </Section>

      <Section title="Typography">
        <p className="text-display">Display 36/44</p>
        <p className="text-title mt-2">Title 24/32</p>
        <p className="text-heading mt-2">Heading 18/28</p>
        <p className="mt-2">Body 15/24 — clear, plain language for residents and personnel.</p>
        <p className="text-label mt-2">Label 13/20</p>
        <p className="text-eyebrow mt-2 text-brand">Eyebrow 12/16</p>
      </Section>

      <Section title="Buttons">
        <div className="flex flex-wrap items-center gap-3">
          <Button>Primary</Button>
          <Button variant="secondary">Secondary</Button>
          <Button variant="ghost">Ghost</Button>
          <Button variant="danger">Danger</Button>
          <Button loading>Saving</Button>
          <Button disabled>Disabled</Button>
          <Button size="sm">Small</Button>
        </div>
      </Section>

      <Section title="Status badges">
        <div className="flex flex-wrap gap-2">
          <Badge>Submitted</Badge>
          <Badge tone="warning">For Review</Badge>
          <Badge tone="brand">Assigned</Badge>
          <Badge tone="brand">In Progress</Badge>
          <Badge tone="success">Resolved</Badge>
          <Badge tone="warning">For Revision</Badge>
          <Badge tone="success">Approved</Badge>
          <Badge tone="danger">Rejected</Badge>
        </div>
      </Section>

      <Section title="Form controls">
        <div className="grid max-w-2xl gap-5 sm:grid-cols-2">
          <Field label="Full name" required>
            {(p) => <Input {...p} placeholder="Juan Dela Cruz" />}
          </Field>
          <Field label="Barangay" required error="Select a barangay.">
            {(p) => (
              <Select {...p} defaultValue="">
                <option value="" disabled>
                  Select barangay
                </option>
              </Select>
            )}
          </Field>
          <div className="sm:col-span-2">
            <Field label="Description" required hint="Describe what happened in your own words.">
              {(p) => <Textarea {...p} />}
            </Field>
          </div>
        </div>
      </Section>

      <Section title="Feedback">
        <div className="max-w-2xl space-y-3">
          <Alert title="Information">Neutral notice using the brand rule.</Alert>
          <Alert tone="success" title="Success">Action completed.</Alert>
          <Alert tone="warning" title="Warning">Requires attention.</Alert>
          <Alert tone="danger" title="Error">Something failed.</Alert>
          <div className="flex gap-2 pt-2">
            <Button variant="secondary" onClick={() => toast.success('Sample success notification.')}>
              Show toast
            </Button>
            <Button variant="secondary" onClick={() => setConfirmOpen(true)}>
              Open confirmation dialog
            </Button>
          </div>
        </div>
        <ConfirmDialog open={confirmOpen} title="Confirm action" confirmLabel="Confirm" onConfirm={() => setConfirmOpen(false)} onCancel={() => setConfirmOpen(false)}>
          Consequential actions ask for confirmation before they are sent.
        </ConfirmDialog>
      </Section>

      <Section title="Table and empty state">
        <DataTable
          columns={[
            { key: 'ref', header: 'Reference No.', render: (r) => <span className="font-medium">{r.ref}</span> },
            { key: 'barangay', header: 'Barangay', render: (r) => r.barangay },
            { key: 'status', header: 'Status', render: (r) => <Badge tone={r.tone}>{r.status}</Badge> },
          ]}
          rows={sampleRows}
          rowKey={(r) => r.ref}
        />
        <div className="mt-6">
          <EmptyState title="No concerns yet" description="Concerns submitted by residents will appear here." />
        </div>
      </Section>
    </Container>
  )
}
