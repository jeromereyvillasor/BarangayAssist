import { ArrowRight } from 'lucide-react'
import { Link } from 'react-router-dom'
import { ButtonLink } from '../../components/common/Button'
import { Container } from '../../components/common/Container'
import { CoverageSection } from './landing/CoverageSection'
import { TrackPanel } from './landing/TrackPanel'

const concernSteps = [
  { title: 'Submit your concern', text: 'Describe the issue, select the barangay, give the specific location and your contact number. A photo is optional.' },
  { title: 'Receive a reference number', text: 'The system records your concern and issues a unique reference number for tracking.' },
  { title: 'AI-assisted classification', text: 'The description is analyzed to suggest a category. The responsible office comes from the municipality\'s routing rules, never from the AI.' },
  { title: 'Personnel review', text: 'Authorized personnel confirm or correct the suggestion before anything is assigned.' },
  { title: 'Assignment and action', text: 'The concern is assigned to the responsible personnel, who record progress and resolution.' },
  { title: 'Track the outcome', text: 'Follow each status change using your reference number until the concern is resolved.' },
]

const eventSteps = [
  { title: 'Submit event details', text: 'Provide the event title, type, purpose, proposed date, time, venue, and expected attendees.' },
  { title: 'Receive a reference number', text: 'The suggestion is recorded and a unique reference number is issued.' },
  { title: 'Personnel review', text: 'Authorized LGU or barangay personnel review the suggestion and any supporting documents.' },
  { title: 'Decision is recorded', text: 'Personnel approve, reject, or ask for more information or a revision, with remarks.' },
  { title: 'Track the decision', text: 'Check the current status and the recorded remarks using your reference number.' },
]

function StepList({ steps }: { steps: Array<{ title: string; text: string }> }) {
  return (
    <ol className="divide-y divide-line border-y border-line">
      {steps.map((step, i) => (
        <li key={step.title} className="grid grid-cols-[2.5rem_1fr] gap-3 py-4">
          <span className="text-sm font-semibold text-brand tabular-nums">{String(i + 1).padStart(2, '0')}</span>
          <div>
            <p className="font-medium">{step.title}</p>
            <p className="mt-0.5 text-sm text-ink-muted">{step.text}</p>
          </div>
        </li>
      ))}
    </ol>
  )
}

function ServiceBlock(props: {
  id: string
  eyebrow: string
  title: string
  description: string
  requirements: string[]
  note: string
  primary: { to: string; label: string }
  secondary: { to: string; label: string }
}) {
  return (
    <section id={props.id} aria-labelledby={`${props.id}-heading`} className="scroll-mt-6 py-10 first:pt-0 last:pb-0 lg:py-0">
      <p className="text-eyebrow text-brand">{props.eyebrow}</p>
      <h3 id={`${props.id}-heading`} className="text-title mt-1">
        {props.title}
      </h3>
      <p className="mt-3 text-ink-muted">{props.description}</p>

      <h4 className="text-label mt-6 text-ink">What you will need</h4>
      <ul className="mt-2 space-y-1.5 text-sm">
        {props.requirements.map((r) => (
          <li key={r} className="flex gap-2.5">
            <span aria-hidden="true" className="mt-2 h-1 w-1 shrink-0 bg-brand" />
            {r}
          </li>
        ))}
      </ul>
      <p className="mt-5 text-[13px] text-ink-muted">{props.note}</p>

      <div className="mt-6 flex flex-wrap gap-2">
        <ButtonLink to={props.primary.to}>{props.primary.label}</ButtonLink>
        <ButtonLink to={props.secondary.to} variant="secondary">
          {props.secondary.label}
        </ButtonLink>
      </div>
    </section>
  )
}

export function LandingPage() {
  return (
    <>
      {/* Hero */}
      <section className="border-b border-line bg-surface">
        <Container className="grid gap-10 py-14 lg:grid-cols-[1.35fr_1fr] lg:items-start lg:py-20">
          <div>
            <p className="text-eyebrow text-brand">Municipality of Bongabong, Oriental Mindoro</p>
            <h1 className="text-display mt-3 max-w-xl">Report community concerns and suggest barangay events in one place.</h1>
            <p className="mt-5 max-w-xl text-[17px] leading-7 text-ink-muted">
              BarangayAssist gives residents a single channel to raise concerns and submit event suggestions, and gives authorized LGU and
              barangay personnel an organized way to review, assign, and act on them.
            </p>
            <div className="mt-8 flex flex-wrap gap-3">
              <ButtonLink to="/concerns/submit" size="lg">
                Submit a Concern
              </ButtonLink>
              <ButtonLink to="/event-requests/submit" size="lg" variant="secondary">
                Submit an Event Suggestion
              </ButtonLink>
            </div>
            <dl className="mt-12 grid max-w-xl grid-cols-1 gap-6 border-t border-line pt-6 sm:grid-cols-3">
              <div>
                <dt className="text-label text-ink">No account needed</dt>
                <dd className="mt-1 text-sm text-ink-muted">Residents submit and track with a reference number.</dd>
              </div>
              <div>
                <dt className="text-label text-ink">Reviewed by people</dt>
                <dd className="mt-1 text-sm text-ink-muted">Every decision is made by authorized personnel.</dd>
              </div>
              <div>
                <dt className="text-label text-ink">Traceable records</dt>
                <dd className="mt-1 text-sm text-ink-muted">Status changes and remarks are kept on record.</dd>
              </div>
            </dl>
          </div>
          <TrackPanel />
        </Container>
      </section>

      {/* Emergency notice */}
      <div className="border-b border-line bg-warning-soft">
        <Container className="py-3 text-sm text-ink">
          <span className="font-semibold">Not for emergencies.</span> BarangayAssist does not replace emergency response channels. For
          emergencies, contact your barangay hall or the appropriate emergency services directly.
        </Container>
      </div>

      {/* Services */}
      <div className="border-b border-line py-16">
        <Container className="grid divide-y divide-line lg:grid-cols-2 lg:gap-16 lg:divide-y-0">
          <ServiceBlock
            id="concerns"
            eyebrow="Service 1"
            title="Citizen Concerns"
            description="Report damaged public facilities, sanitation problems, environmental issues, safety matters, requests for assistance, and other community concerns."
            requirements={[
              'Your name and contact number',
              'The barangay where the concern is located',
              'The specific location, such as purok, street, or landmark',
              'A clear description in your own words',
              'A supporting photo, if available',
            ]}
            note="The suggested category and routing are produced with AI assistance and are always reviewed by authorized personnel before assignment."
            primary={{ to: '/concerns/submit', label: 'Submit a Concern' }}
            secondary={{ to: '/concerns/track', label: 'Track a Concern' }}
          />
          <ServiceBlock
            id="event-requests"
            eyebrow="Service 2"
            title="Barangay Event Suggestions"
            description="Inform the LGU or your barangay about a planned community event or activity and submit it for evaluation."
            requirements={[
              'Organizer name and contact number',
              'Event title, type, and purpose',
              'Proposed date, time, and venue',
              'Expected number of attendees',
              'Supporting documents, when required',
            ]}
            note="Submitting a suggestion online does not guarantee approval, venue availability, funding, equipment, or other resources."
            primary={{ to: '/event-requests/submit', label: 'Submit an Event Suggestion' }}
            secondary={{ to: '/event-requests/track', label: 'Track an Event Suggestion' }}
          />
        </Container>
      </div>

      {/* How it works */}
      <section id="how-it-works" aria-labelledby="how-heading" className="scroll-mt-6 border-b border-line bg-surface py-16">
        <Container>
          <div className="max-w-2xl">
            <p className="text-eyebrow text-brand">How It Works</p>
            <h2 id="how-heading" className="text-title mt-1">
              Two separate processes, each with a clear record
            </h2>
          </div>
          <div className="mt-10 grid gap-12 lg:grid-cols-2">
            <div>
              <h3 className="text-heading mb-4">Citizen concern process</h3>
              <StepList steps={concernSteps} />
            </div>
            <div>
              <h3 className="text-heading mb-4">Event suggestion process</h3>
              <StepList steps={eventSteps} />
            </div>
          </div>
        </Container>
      </section>

      {/* About */}
      <section id="about" aria-labelledby="about-heading" className="scroll-mt-6 border-b border-line py-16">
        <Container className="grid gap-10 lg:grid-cols-[1fr_1.5fr]">
          <div>
            <p className="text-eyebrow text-brand">About the System</p>
            <h2 id="about-heading" className="text-title mt-1">
              AI assists. Personnel decide.
            </h2>
          </div>
          <div className="space-y-4 text-ink-muted">
            <p>
              Residents describe concerns in their own words. BarangayAssist uses AI-assisted analysis to suggest a category and an
              appropriate office or personnel, helping receiving staff sort submissions faster and more consistently.
            </p>
            <p>
              These suggestions are advisory only. Authorized LGU or barangay personnel review every concern and confirm or change the
              classification and routing before it is assigned. The original suggestion and the final human decision are kept as
              separate records, together with the name of the person who confirmed it.
            </p>
            <p>
              Event suggestions follow their own review process and are never decided by AI. Each approval, rejection, or request for
              revision is recorded with the reviewer and their remarks.
            </p>
          </div>
        </Container>
      </section>

      <CoverageSection />

      {/* Contact */}
      <section id="contact" aria-labelledby="contact-heading" className="scroll-mt-6 py-16">
        <Container className="grid gap-10 lg:grid-cols-[1fr_1.5fr]">
          <div>
            <p className="text-eyebrow text-brand">Contact</p>
            <h2 id="contact-heading" className="text-title mt-1">
              Need help with a submission?
            </h2>
          </div>
          <div className="grid gap-8 sm:grid-cols-2">
            <div className="border-t-2 border-brand pt-4">
              <h3 className="font-semibold">Your barangay hall</h3>
              <p className="mt-2 text-sm text-ink-muted">
                For questions about a concern or event in your barangay, visit or contact your barangay hall during office hours.
              </p>
            </div>
            <div className="border-t-2 border-brand pt-4">
              <h3 className="font-semibold">Municipal Hall of Bongabong</h3>
              <p className="mt-2 text-sm text-ink-muted">
                For municipal-level concerns, contact the Local Government Unit of Bongabong, Oriental Mindoro.
              </p>
            </div>
            <p className="text-sm sm:col-span-2">
              <Link to="/concerns/track" className="inline-flex items-center gap-1.5 font-medium">
                Already submitted? Track your concern <ArrowRight size={15} aria-hidden="true" />
              </Link>
            </p>
          </div>
        </Container>
      </section>
    </>
  )
}
