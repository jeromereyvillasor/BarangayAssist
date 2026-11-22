// MANUAL VERIFICATION SCRIPT (Phase 6 browser check). Started by phase6-review-stack.sh against an isolated
// stack only; never run it against the live servers. Test passwords come from the stack script (random per run).
import { spawn, execSync } from 'node:child_process'
import { writeFileSync } from 'node:fs'

const outDir = process.argv[2]
const BASE = `http://localhost:${process.argv[3]}`
const PORT = 9337
const profile = `${outDir}\\cdp-p6-${Date.now()}`
const EDGE = process.env.EDGE_PATH ?? 'C:\\Program Files (x86)\\Microsoft\\Edge\\Application\\msedge.exe'
const edge = spawn(EDGE, ['--headless=new', '--disable-gpu', `--remote-debugging-port=${PORT}`, `--user-data-dir=${profile}`, 'about:blank'], { stdio: 'ignore' })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const killEdge = () => {
  edge.kill()
  try { execSync(`powershell -NoProfile -Command "Get-CimInstance Win32_Process -Filter \\"Name='msedge.exe'\\" | Where-Object { $_.CommandLine -like '*cdp-p6-*' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }"`, { stdio: 'ignore' }) } catch {}
}
const watchdog = setTimeout(() => { console.log('FAIL  overall timeout'); killEdge(); process.exit(1) }, 180000)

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
// Select or input found by its visible label text.
const control = (label) => `(() => { const l = [...document.querySelectorAll('label')].find(l => l.textContent.trim().startsWith(${JSON.stringify(label)})); return l && document.getElementById(l.htmlFor) })()`
const setValue = (label, value) =>
  evaluate(`(() => { const el = ${control(label)}; const proto = el instanceof HTMLSelectElement ? HTMLSelectElement.prototype : el instanceof HTMLTextAreaElement ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype; Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, ${JSON.stringify(value)}); el.dispatchEvent(new Event('input', { bubbles: true })); el.dispatchEvent(new Event('change', { bubbles: true })); })()`)
const valueOf = (label) => evaluate(`(() => { const el = ${control(label)}; return el ? el.value : null })()`)
const selectedText = (label) => evaluate(`(() => { const el = ${control(label)}; return el ? el.options[el.selectedIndex].textContent : null })()`)
const click = (label, selector = 'button') =>
  evaluate(`(() => { const b = [...document.querySelectorAll(${JSON.stringify(selector)})].filter(b => b.textContent.trim() === ${JSON.stringify(label)}).pop(); if (!b) return false; b.click(); return true })()`)
// The review form's own submit button (the closed <dialog> also contains a button with the same label).
const submitForm = () => evaluate(`document.querySelector('form[aria-label="Review decision"] button[type=submit]').click()`)
const dialogOpen = 'document.querySelector("dialog[open]")'
const confirmDialog = (label) => evaluate(`[...document.querySelectorAll('dialog[open] button')].find(b => b.textContent.trim() === ${JSON.stringify(label)}).click()`)
async function go(path) {
  await send('Page.navigate', { url: BASE + path })
  await sleep(500)
  await waitFor('document.readyState === "complete"', 'page load')
}
async function shot(name) {
  await sleep(400)
  const { cssContentSize } = await send('Page.getLayoutMetrics')
  const { data } = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true, clip: { x: 0, y: 0, width: cssContentSize.width, height: Math.min(cssContentSize.height, 3200), scale: 1 } })
  writeFileSync(`${outDir}\\${name}.png`, Buffer.from(data, 'base64'))
}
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
  await click('Sign out')
  await waitFor('location.pathname === "/login"', 'signed out')
}
async function openConcern(fragment) {
  await go('/staff/concerns')
  await waitFor(has(fragment), `list row ${fragment}`)
  await evaluate(`[...document.querySelectorAll('tbody tr')].find(r => r.innerText.toLowerCase().includes(${JSON.stringify(fragment.toLowerCase())})).click()`)
  await waitFor(has('Final decision'), 'detail page')
  // The review form loads the active categories separately.
  if (await evaluate(has('Review and decide') + ' || ' + has('Revise or assign'))) {
    await waitFor(`${control('Category')} && ${control('Category')}.options.length > 1`, 'category options')
  }
}

const results = []
const check = (label, ok, detail = '') => results.push(`${ok ? 'PASS' : 'FAIL'}  ${label}${ok || !detail ? '' : ` (${detail})`}`)

try {
  await send('Page.enable')
  await send('Runtime.enable')
  await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false })

  // ---------------------------------------------------------------- reviewer: list
  await signIn('reviewer@ui.test', process.env.UI_REVIEWER_PW, '/staff')
  await go('/staff/concerns')
  await waitFor(has('streetlight'), 'concern list')
  const headers = await evaluate('[...document.querySelectorAll("thead th")].map(th => th.textContent.trim())')
  check('list has separate "AI suggestion" and "Confirmed" columns', headers.includes('AI suggestion') && headers.includes('Confirmed'), JSON.stringify(headers))
  const rowA = await evaluate('[...document.querySelectorAll("tbody tr")].find(r => r.innerText.includes("streetlight")).innerText')
  check('list row shows the AI category and "Not yet" confirmed', rowA.includes('Infrastructure') && rowA.includes('Not yet'), rowA)
  await shot('p6-list')

  // ---------------------------------------------------------------- reviewer: concern A
  await openConcern('streetlight')
  const detailA = await text()
  check('AI panel is labelled advisory', detailA.includes('AI suggestion') && detailA.toLowerCase().includes('advisory only'))
  check('suggested category, destination, and personnel are shown', ['Infrastructure', 'Test Municipal Office', 'UI Field Worker'].every((t) => detailA.includes(t)))
  check('no confidence percentage or score is shown', !/\d+\s?%|0\.\d/.test(detailA.split('Classification and routing')[1] ?? detailA))
  check('the AI panel and the final decision are separate sections', detailA.includes('Final decision') && detailA.includes('Not yet classified'))
  await shot('p6-review-before')

  await click('Use AI suggestion')
  await waitFor(`${control('Personnel')} && ${control('Personnel')}.value !== ''`, 'suggested personnel selected')
  check('"Use AI suggestion" fills the category and personnel; the routed office is shown, not chosen', (await selectedText('Category')) === 'Infrastructure' && (await selectedText('Personnel')).startsWith('UI Field Worker') && (await evaluate(has('Routed to'))) && (await evaluate(has('Test Municipal Office'))))
  check('the reviewer has no office selector (routed office only)', !(await evaluate(`Boolean(${control('Office')})`)) && !(await evaluate(has('Receiving office'))))
  check('remarks stay optional when the decision matches', !(await evaluate(has('Required: your decision differs'))))

  const infrastructure = await valueOf('Category')
  const sanitation = await evaluate(`[...${control('Category')}.options].find(o => o.textContent === 'Sanitation').value`)
  await setValue('Category', sanitation)
  await waitFor(has('Required: your decision differs'), 'remarks required hint')
  check('changing the category makes remarks required', true)
  await waitFor(has('No route for this category'), 'missing route notice')
  check('a category without a rule shows the missing-route notice and offers no assignment', !(await evaluate(has('Assign personnel of'))))
  await submitForm()
  await waitFor(has('Explain why your decision differs'), 'client-side remarks error')
  check('saving a change without remarks is blocked before the confirmation dialog', !(await evaluate(`Boolean(${dialogOpen})`)))

  await setValue('Category', infrastructure)
  await click('Use AI suggestion')
  await waitFor(`${control('Personnel')} && ${control('Personnel')}.value !== ''`, 'suggestion re-applied')
  await submitForm()
  await waitFor(dialogOpen, 'confirmation dialog')
  check('nothing is saved before the reviewer confirms', await evaluate(has('Not yet classified')))
  const dialog = await evaluate(`${dialogOpen}.innerText`)
  check('confirmation dialog summarises the decision before saving', dialog.includes('Infrastructure') && dialog.includes('Routed to') && dialog.includes('Test Municipal Office') && dialog.includes('UI Field Worker') && dialog.includes('Matches the AI suggestion'), dialog)
  await shot('p6-review-dialog')
  await confirmDialog('Confirm and assign')
  await waitFor(`${has('Matches AI suggestion')} && !${has('Review and decide')}`, 'saved decision without form')
  const afterA = await text()
  check('after assignment: Assigned, matched badge, reviewer, and no review form', afterA.includes('Assigned') && afterA.includes('UI Test Reviewer') && afterA.includes('UI Field Worker') && !afterA.includes('Revise or assign'))
  await shot('p6-review-after')

  // ---------------------------------------------------------------- reviewer: concern B (no category)
  await openConcern('karaoke')
  check('no-category result is explained', await evaluate(has('did not match this concern to a listed category')))
  const safety = await evaluate(`[...${control('Category')}.options].find(o => o.textContent === 'Public Safety').value`)
  await setValue('Category', safety)
  await waitFor(has('No route for this category'), 'no destination notice')
  check('no configured destination: notice shown, no Routing link for non-administrators', !(await evaluate(has('Open Routing destinations'))))
  check('remarks optional when there was no AI category', !(await evaluate(has('Required: your decision differs'))))
  await shot('p6-no-destination')
  await submitForm()
  await waitFor(dialogOpen, 'dialog B')
  await confirmDialog('Save classification')
  await waitFor(has('Revise or assign'), 'classification saved')
  check('category saved without assignment; concern stays reviewable', (await text()).includes('Public Safety'))
  check('the saved concern shows the recorded routing problem to the reviewer', await evaluate(has('Not routed: no routing rule')))

  // ---------------------------------------------------------------- administrator
  await signOut()
  await signIn('admin@ui.test', process.env.UI_ADMIN_PW, '/staff')
  await waitFor(has('AI service'), 'dashboard')
  const dash = await text()
  check('dashboard shows AI readiness and the awaiting-review link', dash.includes('AI service: configured') && /Review 1 concern awaiting a decision/.test(dash), dash.match(/AI service[^\n]*/)?.[0])
  await openConcern('karaoke')
  await setValue('Category', safety)
  await waitFor(has('Open Routing destinations'), 'admin routing link')
  check('administrators get a Routing destinations link when no destination exists', (await evaluate('[...document.querySelectorAll("a")].find(a => a.textContent.trim() === "Open Routing destinations")?.getAttribute("href")')) === '/staff/admin/routing')

  // ---------------------------------------------------------------- Phase 8: administrator routing page
  await go('/staff/admin/routing')
  await waitFor(has('Routing by category'), 'routing page')
  // The routing summary and the legacy list load after the page; wait for both.
  const section = (title) => `([...document.querySelectorAll('section')].find(s => s.innerText.includes(${JSON.stringify(title)}))?.innerText ?? '')`
  try {
    await waitFor(`${section('Routing by category')}.includes('Test Municipal Office') && ${has('Review needed')}`, 'routing summary and legacy rules', 20000)
  } catch {
    results.push(`INFO  routing page did not finish loading: ${(await evaluate(section('Routing by category'))).replace(/\s+/g, ' ').slice(0, 300)}`)
  }
  const routingPage = await text()
  check('routing summary shows Infrastructure routed and other categories without a route', routingPage.includes('Routed') && routingPage.includes('No route') && routingPage.includes('Test Municipal Office'))
  check('the routing check has no barangay selector', (await evaluate(`[...document.querySelectorAll('section')].find(s => s.innerText.includes('Check routing')).querySelectorAll('select').length`)) === 1)
  check('legacy barangay rules are listed under "Review needed"', routingPage.includes('Review needed: legacy barangay rules') && routingPage.includes('never used to route concerns'))
  await click('Add routing rule')
  await waitFor(dialogOpen, 'add rule form')
  const ruleForm = await evaluate(`${dialogOpen}.innerText`)
  check('the rule form has no "Applies to" barangay field and lists municipal offices only', !ruleForm.includes('Applies to') && ruleForm.includes('Receiving municipal office') && !(await evaluate(`[...${dialogOpen}.querySelectorAll('option')].some(o => o.textContent.includes('Test Barangay Office'))`)))
  await shot('p8-admin-routing')

  // ---------------------------------------------------------------- assigned personnel
  await signOut()
  await signIn('worker@ui.test', process.env.UI_WORKER_PW, '/staff')
  await openConcern('streetlight')
  const workerView = await text()
  check('assigned personnel see the AI suggestion read-only, without review controls or the source', workerView.includes('Infrastructure') && !workerView.includes('Review and decide') && !workerView.includes('Use AI suggestion') && !workerView.includes('Source:'))
  await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true })
  await go(await evaluate('location.pathname'))
  await waitFor(has('Final decision'), 'mobile detail')
  const overflow = await evaluate('document.documentElement.scrollWidth - document.documentElement.clientWidth')
  check('detail page has no horizontal scroll at 390px', overflow <= 0, `overflow ${overflow}px`)
  await shot('p6-mobile-assigned')

  // ---------------------------------------------------------------- Phase 8: status lifecycle (assignee)
  await send('Emulation.setDeviceMetricsOverride', { width: 1440, height: 900, deviceScaleFactor: 1, mobile: false })
  await openConcern('streetlight')
  const statusForm = 'form[aria-label="Status update"]'
  const submitStatus = () => evaluate(`document.querySelector('${statusForm} button[type=submit]').click()`)
  check('the assignee sees a Progress section with Start work only', await evaluate(`Boolean(document.querySelector('${statusForm}'))`) && (await evaluate(`document.querySelector('${statusForm} button[type=submit]').textContent.trim()`)) === 'Start work' && !(await evaluate(has('Resolution remarks'))))
  await submitStatus()
  await waitFor(dialogOpen, 'start work dialog')
  check('starting work asks for confirmation first', (await evaluate('document.querySelector("dialog[open]").innerText')).includes('In Progress'))
  await confirmDialog('Start work')
  await waitFor(`document.querySelector('${statusForm} button[type=submit]')?.textContent.trim() === 'Mark as resolved'`, 'resolve form')
  check('after Start work the concern is In Progress and offers Mark as resolved', (await text()).includes('In Progress'))
  check('the resolution remark is labelled as shown to the resident', await evaluate(has('Shown to the resident on the tracking page')))
  check('the internal note is labelled as staff only', await evaluate(has('For staff only. Never shown to the resident.')))
  await submitStatus()
  await sleep(300)
  check('resolving without a remark is blocked before the confirmation dialog', !(await evaluate(`Boolean(${dialogOpen})`)) && (await evaluate(has('Describe how the concern was resolved'))))
  await setValue('Resolution remarks', 'The damaged post was replaced and the light works again.')
  await setValue('Internal note', 'Spare post taken from the warehouse (internal only).')
  await submitStatus()
  await waitFor(dialogOpen, 'resolve dialog')
  check('the confirmation dialog shows the remark the resident will see', (await evaluate('document.querySelector("dialog[open]").innerText')).includes('The damaged post was replaced'))
  await confirmDialog('Mark as resolved')
  await waitFor(`!document.querySelector('${statusForm}')`, 'status form removed after resolution')
  const resolvedView = await text()
  check('after resolution: Resolved, no further actions, resolution and internal note in the history', resolvedView.includes('Resolved') && resolvedView.includes('The damaged post was replaced') && resolvedView.includes('Spare post taken from the warehouse'), resolvedView.slice(0, 200))
  const referenceNo = await evaluate('document.querySelector("h1").textContent.trim()')
  await shot('p8-resolved-assignee')

  // ---------------------------------------------------------------- Phase 8: reviewer sees no status actions
  await signOut()
  await signIn('reviewer@ui.test', process.env.UI_REVIEWER_PW, '/staff')
  await openConcern('streetlight')
  check('the reviewer sees no status actions', !(await evaluate(`Boolean(document.querySelector('${statusForm}'))`)))

  // ---------------------------------------------------------------- Phase 8: resident tracking
  await signOut()
  await go('/concerns/track')
  await waitFor(control('Reference number'), 'tracking form')
  await setValue('Reference number', referenceNo)
  await setValue('Mobile number used', '09171234567')
  await evaluate('document.querySelector(\'form[aria-label="Track a concern"] button[type=submit]\').click()')
  await waitFor(has('The damaged post was replaced'), 'tracking result')
  const tracked = await text()
  check('the resident sees Resolved, the in-progress message, and the resolution remark', tracked.includes('Resolved') && tracked.includes('The responsible office has started working on your concern.') && tracked.includes('The damaged post was replaced'))
  check('the resident never sees the internal note or staff names', !tracked.includes('warehouse') && !tracked.includes('UI Field Worker') && !tracked.includes('UI Test Reviewer'))
  await shot('p8-resident-tracking')
} catch (error) {
  results.push(`ERROR ${error.message}`)
  try { await shot('p6-error') } catch {}
} finally {
  clearTimeout(watchdog)
  console.log(results.join('\n'))
  ws.close()
  killEdge()
  process.exit(results.some((r) => !r.startsWith('PASS')) ? 1 : 0)
}
