// MANUAL VERIFICATION SCRIPT (Phase 7 browser check). Started by phase7-event-request-stack.sh against an isolated
// stack only; never run it against the live servers. Test passwords come from the stack script (random per run).
// Arguments: <outDir> <uiPort> <pngPath> <pdfPath> <sameDate>
import { spawn, execSync } from 'node:child_process'
import { writeFileSync } from 'node:fs'

const [outDir, uiPort, pngPath, pdfPath, sameDate] = process.argv.slice(2)
const BASE = `http://localhost:${uiPort}`
const PORT = 9338
const PHONE = '0917 123 4567'
const profile = `${outDir}\\cdp-p7-${Date.now()}`
const EDGE = process.env.EDGE_PATH ?? 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe'
const edge = spawn(EDGE, ['--headless=new', '--disable-gpu', `--remote-debugging-port=${PORT}`, `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore' })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const killEdge = () => {
  edge.kill()
  try { execSync(`powershell -NoProfile -Command "Get-CimInstance Win32_Process -Filter \\"Name='msedge.exe'\\" | Where-Object { $_.CommandLine -like '*cdp-p7-*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }"`, { stdio: 'ignore' }) } catch {}
}
const watchdog = setTimeout(() => { console.log('FAIL  overall timeout'); killEdge(); process.exit(1) }, 240000)

let ws
for (let i = 0; i < 60 && !ws; i++) {
  try {
    const page = (await (await fetch(`http://127.0.0.1:${PORT}/json`)).json()).find((t) => t.type === 'page')
    if (page) ws = new WebSocket(page.webSocketDebuggerUrl)
  } catch {}
  await sleep(200)
}
if (ws.readyState !== WebSocket.OPEN) await new Promise((r) => ws.addEventListener('open', r, { once: true }))
let id = 1
const pending = new Map()
ws.addEventListener('message', (e) => {
  const m = JSON.parse(e.data)
  if (m.id && pending.has(m.id)) (pending.get(m.id)(m), pending.delete(m.id))
})
const send = (method, params = {}) =>
  new Promise((res, rej) => {
    const i = id++
    const timer = setTimeout(() => rej(new Error(`timeout: ${method}`)), 15000)
    pending.set(i, (m) => { clearTimeout(timer); m.error ? rej(new Error(`${method}: ${m.error.message}`)) : res(m.result) })
    ws.send(JSON.stringify({ id: i, method, params }))
  })
const evaluate = async (expression) => (await send('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true })).result.value
const waitFor = async (expression, label, timeout = 15000) => {
  const start = Date.now()
  while (Date.now() - start < timeout) {
    if (await evaluate(`Boolean(${expression})`)) return
    await sleep(150)
  }
  throw new Error(`Timed out waiting for: ${label}`)
}
const text = () => evaluate('document.body.innerText')
const has = (t) => `document.body.innerText.toLowerCase().includes(${JSON.stringify(t.toLowerCase())})`
const control = (label, scope = 'document') => `(() => { const l = [...${scope}.querySelectorAll('label')].find(l => l.textContent.trim().startsWith(${JSON.stringify(label)})); return l && document.getElementById(l.htmlFor) })()`
const setValue = (label, value, scope = 'document') =>
  evaluate(`(() => { const el = ${control(label, scope)}; if (!el) throw new Error('no control ${label}'); const proto = el instanceof HTMLSelectElement ? HTMLSelectElement.prototype : el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype; Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, ${JSON.stringify(value)}); el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); })()`)
const valueOf = (label) => evaluate(`(() => { const el = ${control(label)}; return el ? el.value : null })()`)
const clickButton = (label, scope = 'document') => evaluate(`(() => { const b = [...${scope}.querySelectorAll('button')].find(b => b.textContent.trim() === ${JSON.stringify(label)}); if (!b) return false; b.click(); return true })()`)
const submitForm = (ariaLabel) => evaluate(`document.querySelector('form[aria-label="${ariaLabel}"] button[type=submit]').click()`)
const dialogOpen = 'document.querySelector("dialog[open]")'
async function attach(label, files) {
  const { result } = await send('Runtime.evaluate', { expression: control(label) })
  await send('DOM.setFileInputFiles', { files, objectId: result.objectId })
}
async function go(path) {
  await send('Page.navigate', { url: BASE + path })
  await sleep(400)
  await waitFor('document.readyState === "complete"', 'page load')
}
async function shot(name) {
  await sleep(400)
  const { cssContentSize } = await send('Page.getLayoutMetrics')
  const { data } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true, clip: { x: 0, y: 0, width: cssContentSize.width, height: Math.min(cssContentSize.height, 3600), scale: 1 } })
  writeFileSync(`${outDir}\\${name}.png`, Buffer.from(data, 'base64'))
}
const overflow = () => evaluate('document.documentElement.scrollWidth - document.documentElement.clientWidth')
async function signIn(email, password, redirect) {
  await go(`/login?redirect=${encodeURIComponent(redirect)}`)
  await waitFor('document.querySelector("input[type=email]")', 'login form')
  await evaluate(`(() => { for (const [sel, v] of [['input[type=email]', ${JSON.stringify(email)}], ['input[autocomplete=current-password]', ${JSON.stringify(password)}]]) { const el = document.querySelector(sel); Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set.call(el, v); el.dispatchEvent(new Event('input', { bubbles: true })); } })()`)
  await evaluate('document.querySelector("form button[type=submit]").click()')
  await waitFor(`location.pathname === ${JSON.stringify(redirect)}`, `redirect to ${redirect}`)
}
async function signOut() {
  await go('/staff')
  await waitFor('document.querySelector("aside")', 'staff layout')
  await clickButton('Sign out')
  await waitFor('location.pathname === "/login"', 'signed out')
}
async function track(reference) {
  await go(`/event-requests/track?ref=${encodeURIComponent(reference)}`)
  await waitFor(control('Mobile number used'), 'track form')
  await setValue('Mobile number used', PHONE)
  await submitForm('Track an event suggestion')
  await waitFor(`document.querySelector('#result-heading')`, 'tracking result')
}
async function decide(actionLabel, remarks, confirmLabel = actionLabel) {
  await evaluate(`[...document.querySelectorAll('fieldset label')].find(l => l.textContent.startsWith(${JSON.stringify(actionLabel)})).querySelector('input').click()`)
  if (remarks !== null) {
    const label = await evaluate(`[...document.querySelectorAll('label')].map(l => l.textContent.trim()).find(t => /^(Reason for rejection|What the submitter|Conditions or remarks|Remarks)/.test(t))`)
    await setValue(label.replace(/\*$/, '').replace(/\(optional\)$/, '').trim(), remarks)
  }
  await clickButton('Record decision')
  await waitFor(dialogOpen, 'confirmation dialog')
  await evaluate(`[...document.querySelectorAll('dialog[open] button')].find(b => b.textContent.trim() === ${JSON.stringify(confirmLabel)}).click()`)
}
const badge = () => evaluate(`document.querySelector('main h1')?.closest('div')?.parentElement?.querySelector('span')?.textContent ?? ''`)

const results = []
const check = (label, ok, detail = '') => results.push(`${ok ? 'PASS' : 'FAIL'}  ${label}${ok || !detail ? '' : ` (${detail})`}`)

try {
  await send('Page.enable')
  await send('Runtime.enable')
  await send('DOM.enable')
  await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false })

  // ------------------------------------------------------------ public submission
  await go('/event-requests/submit')
  await waitFor(`${control('Type of event or activity')} && ${control('Type of event or activity')}.options.length > 2`, 'event types')
  await waitFor(`${control('Barangay')}.options.length > 2`, 'barangays')
  check('submit page replaces the "module pending" placeholder', !(await evaluate(has('not yet available'))) && (await evaluate(has('Submit a Barangay Event Suggestion'))))

  await setValue('Type of event or activity', 'Other')
  await waitFor(control('Describe the type'), '"Other" description field')
  check('choosing "Other" asks for a description', true)

  await submitForm('Event suggestion form')
  await waitFor(has('Enter the name of the organizer'), 'client-side validation')
  check('empty form shows field errors without sending', await evaluate(has('Choose the proposed event date')))

  await setValue('Organizer or requesting group', 'UI Purok 3 Youth Organization')
  await setValue('Mobile number', PHONE)
  await setValue('Email address', 'ui.organizer@example.test')
  await evaluate(`(() => { const s = ${control('Barangay')}; const o = [...s.options].find(o => o.textContent === 'Poblacion'); Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set.call(s, o.value); s.dispatchEvent(new Event('change', { bubbles: true })); })()`)
  await setValue('Event or activity title', 'UI Youth Basketball League')
  await setValue('Type of event or activity', 'Sports or recreational activity')
  await setValue('Purpose and justification', 'A two-day basketball league for the youth of Purok 3 to promote sports and community spirit.')
  await setValue('Proposed date', sameDate)
  await setValue('Start time', '08:00')
  await setValue('End time', '07:00')
  await setValue('Proposed venue or location', 'Barangay covered court')
  await setValue('Expected participants', '120')
  await submitForm('Event suggestion form')
  await waitFor(has('The end time must be later than the start time.'), 'end time error')
  check('end time before start time is caught on the form', true)
  await setValue('End time', '17:00')

  await attach('Supporting documents', [pngPath, pdfPath])
  await waitFor(has('endorsement-letter.pdf'), 'documents listed')
  check('two supporting documents can be chosen and are listed', await evaluate(has('venue-photo.png')))
  await shot('p7-submit-form')

  await submitForm('Event suggestion form')
  await waitFor(has('Your event suggestion has been received'), 'receipt')
  const reference = (await text()).match(/BA-E-\d{4}-[23456789A-HJ-NP-Z]{8}/)?.[0]
  check('receipt shows a BA-E reference number', Boolean(reference), reference)
  await shot('p7-receipt')

  // ------------------------------------------------------------ public tracking
  await track(reference)
  const tracked = await text()
  check('tracking shows Submitted, details, and document names', tracked.includes('Submitted') && tracked.includes('UI Youth Basketball League') && tracked.includes('endorsement-letter.pdf'))
  check('tracking hides contact details and offers no document links', !tracked.includes('ui.organizer@example.test') && !tracked.includes('UI Purok 3 Youth Organization') && !(await evaluate(`[...document.querySelectorAll('main a')].some(a => a.href.includes('/attachments/'))`)))

  // ------------------------------------------------------------ reviewer
  await signIn('reviewer@ui.test', process.env.UI_REVIEWER_PW, '/staff')
  await waitFor(has('event suggestions awaiting a decision'), 'dashboard event link')
  check('dashboard links to event suggestions awaiting a decision', await evaluate(has('Review 2 event suggestions awaiting a decision')))
  check('reviewer navigation includes Event Suggestions', await evaluate(`[...document.querySelectorAll('aside a')].some(a => a.textContent.trim() === 'Event Suggestions')`))

  await go('/staff/event-requests')
  await waitFor(has('UI Youth Basketball League'), 'list row')
  const headers = await evaluate('[...document.querySelectorAll("thead th")].map(th => th.textContent.trim())')
  check('list shows reference, event, organizer, barangay, date, status, and last decision', ['Reference No.', 'Event or activity', 'Organizer', 'Barangay', 'Proposed date', 'Status', 'Last decision'].every((h) => headers.includes(h)), JSON.stringify(headers))
  await setValue('Reference or title', 'basketball')
  await clickButton('Apply')
  await waitFor(`location.search.includes('search=basketball') && ${has('UI Youth Basketball League')} && !${has('UI Senior Citizens Assembly')}`, 'search applied')
  check('search filters the list', (await evaluate('document.querySelectorAll("tbody tr").length')) === 1)
  await shot('p7-staff-list')

  await evaluate(`[...document.querySelectorAll('tbody tr')].find(r => r.innerText.includes('UI Youth Basketball League')).click()`)
  await waitFor(has('Supporting documents') && `${has('Same date')}`, 'detail page')
  await waitFor(has('Record decision'), 'decision panel')
  const detail = await text()
  check('detail shows organizer contacts to the reviewer', detail.includes('09171234567') && detail.includes('ui.organizer@example.test'))
  check('same-date panel lists the other request', detail.includes('UI Senior Citizens Assembly'))
  const links = await evaluate(`[...document.querySelectorAll('main a')].filter(a => a.href.includes('/attachments/')).map(a => [a.textContent.trim(), a.getAttribute('href')])`)
  check('image opens in a new tab and PDF downloads', links.some(([t]) => t === 'Open in new tab') && links.some(([t]) => t === 'Download'), JSON.stringify(links))
  const pdfHeaders = await evaluate(`fetch(${JSON.stringify(links.find(([t]) => t === 'Download')?.[1])}, { credentials: 'include' }).then(r => [r.status, r.headers.get('content-disposition'), r.headers.get('x-content-type-options')])`)
  check('PDF download is served as an attachment with nosniff', pdfHeaders[0] === 200 && String(pdfHeaders[1]).startsWith('attachment') && pdfHeaders[2] === 'nosniff', JSON.stringify(pdfHeaders))
  const actions = await evaluate(`[...document.querySelectorAll('fieldset label')].map(l => l.querySelector('span span')?.textContent)`)
  check('all five actions are offered while Submitted', JSON.stringify(actions) === JSON.stringify(['Start review', 'Request more information', 'Request revision', 'Approve', 'Reject']), JSON.stringify(actions))

  // Internal note
  await setValue('Internal note', 'UI check: the covered court is free on that date.')
  await submitForm('Add an internal note')
  await waitFor(has('UI check: the covered court is free'), 'note shown')
  check('internal note is added and marked Internal', await evaluate(has('Internal note')) && (await evaluate(has('UI Event Reviewer · Internal'))))

  // Remarks required
  await evaluate(`[...document.querySelectorAll('fieldset label')].find(l => l.textContent.startsWith('Request revision')).querySelector('input').click()`)
  await clickButton('Record decision')
  await waitFor(has('Explain what the submitter needs to provide or change.'), 'remarks required')
  check('a revision request without remarks is blocked before the dialog', !(await evaluate(`Boolean(${dialogOpen})`)))
  await decide('Request revision', 'Please attach the endorsement letter signed by the Purok leader.')
  await waitFor(has('Waiting for the submitter'), 'for revision state')
  const revisionActions = await evaluate(`[...document.querySelectorAll('fieldset label')].map(l => l.querySelector('span span')?.textContent)`)
  check('after a revision request only Reject remains', JSON.stringify(revisionActions) === JSON.stringify(['Reject']), JSON.stringify(revisionActions))
  await shot('p7-staff-detail-revision')
  await signOut()

  // ------------------------------------------------------------ requester update
  await track(reference)
  await waitFor(has('Revision requested'), 'revision alert')
  check('tracking shows the revision request and the reviewer remarks', await evaluate(has('Please attach the endorsement letter signed by the Purok leader.')))
  const publicView = await text()
  check('internal note and reviewer name stay hidden from the requester', !publicView.includes('covered court is free') && !publicView.includes('UI Event Reviewer'))
  await clickButton('Update your request')
  await waitFor(`document.querySelector('form[aria-label="Update your event suggestion"]')`, 'update form')
  check('update form is prefilled with the current details', (await valueOf('Event or activity title')) === 'UI Youth Basketball League' && (await valueOf('Expected participants')) === '120')
  const shownType = await evaluate(`(() => { const s = ${control('Type of event or activity')}; return s ? s.options[s.selectedIndex].textContent : null })()`)
  check('update form shows the stored event type in the select', shownType === 'Sports or recreational activity', String(shownType))
  await setValue('Your response to the reviewer', 'The signed endorsement letter is attached, and we expect more players.')
  await setValue('Expected participants', '150')
  await shot('p7-track-update')
  await submitForm('Update your event suggestion')
  await waitFor(has('Your update was sent'), 'update sent')
  const afterUpdate = await text()
  check('after the update the request is For Review with the change recorded', afterUpdate.includes('For Review') && afterUpdate.includes('Updated by the submitter') && afterUpdate.includes('Expected attendees: 120 → 150'))

  // ------------------------------------------------------------ approval
  await signIn('reviewer@ui.test', process.env.UI_REVIEWER_PW, '/staff/event-requests')
  await waitFor(has('UI Youth Basketball League'), 'list')
  await evaluate(`[...document.querySelectorAll('tbody tr')].find(r => r.innerText.includes('UI Youth Basketball League')).click()`)
  await waitFor(has('Record decision'), 'decision panel')
  await decide('Approve', 'Approved. Coordinate with the barangay hall for the court key.')
  await waitFor(has('A final decision (Approved) has been recorded'), 'final state')
  check('approval is final: no further actions offered', await evaluate(`document.querySelectorAll('fieldset label').length === 0`))
  await shot('p7-staff-detail-approved')

  // Rejection path on the other request (fixture with mobile 09181234567).
  await go('/staff/event-requests')
  await waitFor(has('UI Senior Citizens Assembly'), 'fixture row')
  await evaluate(`[...document.querySelectorAll('tbody tr')].find(r => r.innerText.includes('UI Senior Citizens Assembly')).click()`)
  await waitFor(has('Record decision'), 'fixture decision panel')
  await evaluate(`[...document.querySelectorAll('fieldset label')].find(l => l.textContent.startsWith('Reject')).querySelector('input').click()`)
  await clickButton('Record decision')
  await waitFor(has('Give the reason for rejecting the suggestion.'), 'reject reason required')
  await decide('Reject', 'The barangay hall is reserved for the municipal census that afternoon.')
  await waitFor(has('A final decision (Rejected) has been recorded'), 'rejected state')
  check('a rejection needs a reason and is final', true)
  await signOut()
  const fixtureRef = await (async () => {
    await signIn('admin@ui.test', process.env.UI_ADMIN_PW, '/staff/event-requests')
    await waitFor(has('UI Senior Citizens Assembly'), 'admin list')
    const ref = await evaluate(`[...document.querySelectorAll('tbody tr')].find(r => r.innerText.includes('UI Senior Citizens Assembly')).querySelector('td').textContent.trim()`)
    await signOut()
    return ref
  })()
  await go(`/event-requests/track?ref=${encodeURIComponent(fixtureRef)}`)
  await waitFor(control('Mobile number used'), 'track form')
  await setValue('Mobile number used', '0918 123 4567')
  await submitForm('Track an event suggestion')
  await waitFor(`document.querySelector('#result-heading')`, 'fixture result')
  const rejected = await text()
  check('the requester sees Rejected with the reason and no reviewer name', rejected.includes('Rejected') && rejected.includes('reserved for the municipal census') && !rejected.includes('UI Event Reviewer'))

  await track(reference)
  const approved = await text()
  check('requester sees Approved with the remarks, not the reviewer name', approved.includes('Approved. Coordinate with the barangay hall') && !approved.includes('UI Event Reviewer'))

  // ------------------------------------------------------------ assigned personnel
  await signIn('worker@ui.test', process.env.UI_WORKER_PW, '/staff')
  await waitFor(has('Concerns assigned to you'), 'assigned dashboard loaded')
  check('Assigned Personnel navigation has no Event Suggestions', !(await evaluate(`[...document.querySelectorAll('aside a')].some(a => a.textContent.trim() === 'Event Suggestions')`)))
  check('Assigned Personnel dashboard has no event suggestion section', !(await evaluate(`[...document.querySelectorAll('main h2')].some(h => h.textContent.trim() === 'Barangay event suggestions')`)))
  await go('/staff/event-requests')
  await waitFor(has('You do not have access to this page'), 'restricted panel')
  check('Assigned Personnel see the access-restricted panel', true)
  check('the event suggestion page code is not requested for Assigned Personnel', !(await evaluate('performance.getEntriesByType("resource").some(e => e.name.includes("EventRequestListPage"))')))
  await signOut()

  // ------------------------------------------------------------ mobile 390px
  await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true })
  await go('/event-requests/submit')
  await waitFor(control('Organizer or requesting group'), 'mobile submit')
  check('submit page has no horizontal scroll at 390px', (await overflow()) <= 0, `${await overflow()}px`)
  await shot('p7-mobile-submit')
  await track(reference)
  check('tracking result has no horizontal scroll at 390px', (await overflow()) <= 0, `${await overflow()}px`)
  await shot('p7-mobile-track')
  await signIn('reviewer@ui.test', process.env.UI_REVIEWER_PW, '/staff/event-requests')
  await waitFor(has('UI Youth Basketball League'), 'mobile list')
  check('staff list has no page-level horizontal scroll at 390px', (await overflow()) <= 0, `${await overflow()}px`)
  await evaluate(`[...document.querySelectorAll('tbody tr')].find(r => r.innerText.includes('UI Youth Basketball League')).click()`)
  await waitFor(has('Same date'), 'mobile detail')
  check('staff detail has no horizontal scroll at 390px', (await overflow()) <= 0, `${await overflow()}px`)
  await shot('p7-mobile-staff-detail')

  // ------------------------------------------------------------ concern module still intact
  await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false })
  await go('/staff/concerns')
  await waitFor(has('Citizen concerns'), 'concern list')
  check('citizen concern list still loads', (await evaluate('document.querySelectorAll("thead th").length')) > 0)
  await go('/concerns/submit')
  await waitFor(has('Submit a Citizen Concern'), 'concern form')
  check('citizen concern form still loads', true)
} catch (error) {
  results.push(`ERROR ${error.message}`)
  try { await shot('p7-error') } catch {}
} finally {
  clearTimeout(watchdog)
  console.log(results.join('\n'))
  ws.close()
  killEdge()
  process.exit(results.some((r) => !r.startsWith('PASS')) ? 1 : 0)
}
