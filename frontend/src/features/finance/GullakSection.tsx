import { ChevronLeft, ChevronRight, CircleCheck, History, Minus, Pencil, PiggyBank, Plus, RefreshCw, Trash2, WalletCards } from 'lucide-react'
import { useCallback, useEffect, useId, useRef, useState } from 'react'
import type { FormEvent } from 'react'
import { ConfirmDialog, Modal } from '../../components/ui/Feedback'
import { useAuth } from '../auth/AuthContext'
import { can } from '../auth/permissions'
import { api, errorMessage } from '../../lib/api'
import type { ApiEnvelope, Paginated, SavingsPot, SavingsPotMovement, SavingsPotOverview, SavingsPotPurpose, SavingsPotSchedule } from '../../types/api'

type PotForm = SavingsPot | 'new' | null
type MovementForm = { pot: SavingsPot; type: 'deposit' | 'withdrawal' } | null
type HistoryState = { pot: SavingsPot; rows: SavingsPotMovement[]; page: number; lastPage: number; total: number } | null

const PURPOSES: Array<{ value: SavingsPotPurpose; label: string }> = [
  { value: 'salary', label: 'Salary' },
  { value: 'rent', label: 'Rent' },
  { value: 'emi', label: 'EMI' },
  { value: 'emergency', label: 'Emergency fund' },
  { value: 'other', label: 'Other goal' },
]
const money = (value: string | number | undefined, currency: string) => new Intl.NumberFormat('en-IN', { style: 'currency', currency, maximumFractionDigits: 2 }).format(Number(value ?? 0))
const dateOnly = (value?: string | null) => value?.slice(0, 10) ?? ''
const displayDate = (value?: string | null) => {
  const raw = dateOnly(value)
  if (!raw) return ''
  const date = new Date(`${raw}T00:00:00`)
  return Number.isNaN(date.getTime()) ? raw : date.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' })
}
const firstName = (name?: string | null) => name?.trim().split(/\s+/)[0] ?? ''
const idempotencyHeaders = () => ({ 'Idempotency-Key': globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}` })
const purposeLabel = (purpose: SavingsPotPurpose) => PURPOSES.find((entry) => entry.value === purpose)?.label ?? 'Savings goal'
const ordinal = (day: number) => {
  if (day % 100 >= 11 && day % 100 <= 13) return `${day}th`
  if (day % 10 === 1) return `${day}st`
  if (day % 10 === 2) return `${day}nd`
  if (day % 10 === 3) return `${day}rd`
  return `${day}th`
}
const monthlyTargetDate = (today: string, targetDay: number) => {
  const current = new Date(`${today}T00:00:00`)
  if (Number.isNaN(current.getTime()) || targetDay < 1 || targetDay > 31) return ''
  const dateFor = (year: number, month: number) => new Date(year, month, Math.min(targetDay, new Date(year, month + 1, 0).getDate()))
  let candidate = dateFor(current.getFullYear(), current.getMonth())
  if (candidate < current) candidate = dateFor(current.getFullYear(), current.getMonth() + 1)
  const year = candidate.getFullYear()
  const month = String(candidate.getMonth() + 1).padStart(2, '0')
  const day = String(candidate.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}
const TARGET_DAYS = Array.from({ length: 31 }, (_, index) => index + 1)

function GullakIllustration({ progress }: { progress: number }) {
  const rawId = useId()
  const clipId = `gullak-${rawId.replace(/:/g, '')}`
  const fillHeight = 92 * Math.min(Math.max(progress, 0), 100) / 100
  return <svg className="gullak-pot-art" viewBox="0 0 150 145" aria-hidden="true" focusable="false">
    <defs><clipPath id={clipId}><path d="M45 36c-15 13-25 33-25 55 0 33 22 50 55 50s55-17 55-50c0-22-10-42-25-55-6-5-7-11-4-18H49c3 7 2 13-4 18Z" /></clipPath></defs>
    <path d="M45 36c-15 13-25 33-25 55 0 33 22 50 55 50s55-17 55-50c0-22-10-42-25-55-6-5-7-11-4-18H49c3 7 2 13-4 18Z" fill="#f3dfd5" />
    <rect x="18" y={141 - fillHeight} width="114" height={fillHeight} fill="#c96f4d" clipPath={`url(#${clipId})`} />
    <path d="M45 36c-15 13-25 33-25 55 0 33 22 50 55 50s55-17 55-50c0-22-10-42-25-55-6-5-7-11-4-18H49c3 7 2 13-4 18Z" fill="none" stroke="#b85f3f" strokeWidth="3" />
    <ellipse cx="75" cy="18" rx="27" ry="9" fill="#d97c58" /><rect x="57" y="22" width="36" height="8" rx="4" fill="#c56a49" />
    <path d="M48 83c9 11 18 11 27 0 9 11 18 11 27 0" fill="none" stroke="#fff2df" strokeWidth="3" /><path d="M34 101h82" stroke="#fff2df" strokeWidth="3" />
    <rect x="62" y="53" width="26" height="4" rx="2" fill="#744231" />
  </svg>
}

function ProgressBar({ value, label }: { value: number; label: string }) {
  const shown = Math.min(Math.max(value, 0), 100)
  return <div className="gullak-progress" role="progressbar" aria-label={label} aria-valuemin={0} aria-valuemax={100} aria-valuenow={Math.round(shown)}><i style={{ width: `${shown}%` }} /></div>
}

export function GullakSection() {
  const { session, activeOutletId } = useAuth()
  const mayManage = can(session, 'finance.manage')
  const currency = session?.hotel.currency_code ?? 'INR'
  const today = session?.hotel.current_business_date ?? new Date().toISOString().slice(0, 10)
  const sectionRef = useRef<HTMLElement>(null)
  const requestSeq = useRef(0)
  const [ready, setReady] = useState(false)
  const [data, setData] = useState<SavingsPotOverview | null>(null)
  const [loading, setLoading] = useState(false)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [formError, setFormError] = useState('')
  const [potForm, setPotForm] = useState<PotForm>(null)
  const [targetSchedule, setTargetSchedule] = useState<SavingsPotSchedule>('monthly')
  const [targetDay, setTargetDay] = useState('5')
  const [movementForm, setMovementForm] = useState<MovementForm>(null)
  const [movementAmount, setMovementAmount] = useState('')
  const [deleting, setDeleting] = useState<SavingsPot | null>(null)
  const [history, setHistory] = useState<HistoryState>(null)
  const [historyLoading, setHistoryLoading] = useState(false)

  const load = useCallback(async (showSpinner = true) => {
    const seq = ++requestSeq.current
    if (showSpinner) setLoading(true)
    setError('')
    try {
      const response = await api.get<ApiEnvelope<SavingsPotOverview>>('/api/v1/finance/gullaks', { params: { outlet_id: activeOutletId ?? undefined } })
      if (seq === requestSeq.current) setData(response.data.data)
    } catch (requestError) {
      if (seq === requestSeq.current) setError(errorMessage(requestError))
    } finally {
      if (seq === requestSeq.current) setLoading(false)
    }
  }, [activeOutletId])

  useEffect(() => {
    const root = sectionRef.current
    if (!root || ready) return
    const observer = new IntersectionObserver((entries) => {
      if (entries.some((entry) => entry.isIntersecting)) {
        setReady(true)
        observer.disconnect()
      }
    }, { rootMargin: '250px' })
    observer.observe(root)
    return () => observer.disconnect()
  }, [ready])
  useEffect(() => {
    if (!ready) return
    const task = window.setTimeout(() => { void load() }, 0)
    return () => window.clearTimeout(task)
  }, [load, ready])

  function openPotForm(pot: PotForm) {
    const existing = pot && pot !== 'new' ? pot : null
    setTargetSchedule(existing?.target_schedule ?? 'monthly')
    setTargetDay(String(existing?.target_day ?? 5))
    setPotForm(pot)
    setFormError('')
    setSuccess('')
  }

  async function savePot(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (saving || !potForm) return
    const values = new FormData(event.currentTarget)
    const payload = {
      name: String(values.get('name') ?? '').trim(),
      purpose: String(values.get('purpose')),
      target_amount: Number(values.get('target_amount')),
      target_schedule: targetSchedule,
      target_date: targetSchedule === 'one_time' ? String(values.get('target_date') ?? '') || null : null,
      target_day: targetSchedule === 'monthly' ? Number(targetDay) : null,
      notes: String(values.get('notes') ?? '').trim() || null,
    }
    setSaving(true)
    setFormError('')
    try {
      if (potForm === 'new') await api.post('/api/v1/finance/gullaks', payload)
      else await api.patch(`/api/v1/finance/gullaks/${potForm.id}`, payload)
      setPotForm(null)
      setSuccess(potForm === 'new' ? `${payload.name} Gullak created.` : `${payload.name} updated.`)
      await load(false)
    } catch (requestError) {
      setFormError(errorMessage(requestError))
    } finally {
      setSaving(false)
    }
  }

  function openMovement(pot: SavingsPot, type: 'deposit' | 'withdrawal') {
    setMovementForm({ pot, type })
    setMovementAmount('')
    setFormError('')
    setSuccess('')
  }

  async function saveMovement(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!movementForm || saving) return
    const values = new FormData(event.currentTarget)
    const amount = Number(values.get('amount'))
    const payload = {
      type: movementForm.type,
      amount,
      account_type: String(values.get('account_type') ?? '') || null,
      business_date: String(values.get('business_date') ?? today),
      note: String(values.get('note') ?? '').trim() || null,
    }
    setSaving(true)
    setFormError('')
    try {
      await api.post(`/api/v1/finance/gullaks/${movementForm.pot.id}/movements`, payload, { headers: idempotencyHeaders() })
      const verb = movementForm.type === 'deposit' ? 'Added' : 'Took out'
      setSuccess(`${verb} ${money(amount, currency)} ${movementForm.type === 'deposit' ? 'to' : 'from'} ${movementForm.pot.name}.`)
      setMovementForm(null)
      await load(false)
    } catch (requestError) {
      setFormError(errorMessage(requestError))
    } finally {
      setSaving(false)
    }
  }

  async function deletePot() {
    if (!deleting || saving) return
    setSaving(true)
    setError('')
    try {
      const name = deleting.name
      await api.delete(`/api/v1/finance/gullaks/${deleting.id}`)
      setDeleting(null)
      setSuccess(`${name} removed.`)
      await load(false)
    } catch (requestError) {
      setDeleting(null)
      setError(errorMessage(requestError))
    } finally {
      setSaving(false)
    }
  }

  async function loadHistory(pot: SavingsPot, page = 1) {
    setHistoryLoading(true)
    setFormError('')
    try {
      const response = await api.get<Paginated<SavingsPotMovement>>(`/api/v1/finance/gullaks/${pot.id}/movements`, { params: { page, per_page: 10, outlet_id: activeOutletId ?? undefined } })
      setHistory({ pot, rows: response.data.data, page: response.data.meta.current_page, lastPage: response.data.meta.last_page, total: response.data.meta.total })
    } catch (requestError) {
      setFormError(errorMessage(requestError))
      setHistory((current) => current ?? { pot, rows: [], page: 1, lastPage: 1, total: 0 })
    } finally {
      setHistoryLoading(false)
    }
  }

  const editing = potForm && potForm !== 'new' ? potForm : null
  const movement = movementForm
  const previewBalance = movement
    ? Number(movement.pot.current_balance) + (movement.type === 'deposit' ? Number(movementAmount || 0) : -Number(movementAmount || 0))
    : 0
  const summary = data?.summary
  const schedulePreviewDate = targetSchedule === 'monthly' ? monthlyTargetDate(today, Number(targetDay)) : ''

  return <section className="gullak-section" ref={sectionRef} aria-labelledby="gullak-title">
    <header className="gullak-heading"><div><p className="eyebrow">YOUR MONEY, WITH PURPOSE</p><h2 id="gullak-title">Gullak <span aria-hidden="true">*</span></h2><p>Small savings, big peace of mind. Keep your plans on track.</p></div>{mayManage && <button type="button" className="button button-primary" onClick={() => openPotForm('new')}><Plus size={16} />Create a Gullak</button>}</header>
    {error && <p className="form-error form-notice">{error}</p>}
    {success && <p className="form-success form-notice"><CircleCheck size={15} />{success}</p>}
    {!ready || (loading && !data) ? <div className="gullak-loading"><div className="loading-skeleton" /><div className="loading-skeleton" /><div className="loading-skeleton" /></div> : data && <>
      <section className="gullak-overview">
        <div className="gullak-overview-main"><header><span><PiggyBank size={18} /></span><div><strong>Your savings at a glance</strong><small>Across all your Gullaks</small></div><em>{summary && summary.total_remaining === '0.00' && summary.active_count > 0 ? 'Goals reached' : 'On track'}</em></header><div className="gullak-overview-values"><span><small>Total saved</small><strong>{money(summary?.total_saved, currency)}</strong></span><span><small>Left to save</small><strong>{money(summary?.total_remaining, currency)}</strong></span><span><small>Total goal</small><strong>{money(summary?.total_goal, currency)}</strong></span></div><ProgressBar value={summary?.progress_percent ?? 0} label="Overall Gullak savings progress" /><footer><small>{Math.round(summary?.progress_percent ?? 0)}% of your goals reached</small><small>{summary?.active_count ?? 0} active Gullak{summary?.active_count === 1 ? '' : 's'}</small></footer></div>
        <aside className="gullak-final"><span><WalletCards size={17} />Final Savings Gullak</span><strong>{money(summary?.total_saved, currency)}</strong><small>Your total across every Gullak</small><footer><span>{summary?.active_count ?? 0} pots combined</span><b>All yours</b></footer></aside>
      </section>
      <div className="gullak-list-heading"><div><h3>Your Gullaks <span>{data.gullaks.length}</span></h3><p>Track your monthly commitments and watch your savings grow.</p></div>{mayManage && <button type="button" onClick={() => openPotForm('new')}><Plus size={15} />Add a Gullak</button>}</div>
      <div className="gullak-grid">
        {data.gullaks.map((pot) => <article className="gullak-card" key={pot.id}>
          <header><span className={pot.progress_percent >= 100 ? 'complete' : ''}>{Math.round(pot.progress_percent)}% saved</span>{mayManage && <div><button type="button" title={`Edit ${pot.name}`} aria-label={`Edit ${pot.name}`} onClick={() => openPotForm(pot)}><Pencil size={15} /></button><button type="button" title={`Delete ${pot.name}`} aria-label={`Delete ${pot.name}`} onClick={() => setDeleting(pot)}><Trash2 size={15} /></button></div>}</header>
          <GullakIllustration progress={pot.progress_percent} />
          <h3>{pot.name}</h3><small>{purposeLabel(pot.purpose)}</small>
          <p className="gullak-card-schedule"><strong>{pot.target_schedule === 'monthly' ? `${ordinal(pot.target_day ?? 1)} of every month` : pot.target_date ? `By ${displayDate(pot.target_date)}` : 'No target date'}</strong>{pot.next_target_date && <span>Next due {displayDate(pot.next_target_date)}</span>}</p>
          <ProgressBar value={pot.progress_percent} label={`${pot.name} savings progress`} />
          <div className="gullak-card-values"><span><strong>{money(pot.current_balance, currency)}</strong><small>saved</small></span><span><strong>{money(pot.remaining_amount, currency)}</strong><small>left of {money(pot.target_amount, currency)}</small></span></div>
          <div className="gullak-card-actions">{mayManage && <><button type="button" className="button button-secondary" onClick={() => openMovement(pot, 'deposit')}><Plus size={14} />Add</button><button type="button" className="button button-secondary" disabled={Number(pot.current_balance) <= 0} onClick={() => openMovement(pot, 'withdrawal')}><Minus size={14} />Take out</button></>}<button type="button" className="gullak-history-button" onClick={() => void loadHistory(pot)}><History size={14} />History</button></div>
        </article>)}
        {mayManage && <button type="button" className="gullak-new-card" onClick={() => openPotForm('new')}><span><Plus size={24} /></span><strong>Start a new Gullak</strong><small>Give your next goal a name.</small></button>}
        {!data.gullaks.length && !mayManage && <p className="gullak-empty">No Gullaks have been created for this outlet.</p>}
      </div>
    </>}

    <Modal open={potForm !== null} title={editing ? `Edit ${editing.name}` : 'Create a Gullak'} description="Set a clear savings target. You can add or take out money whenever needed." onClose={() => !saving && setPotForm(null)}>
      <form className="compact-form gullak-form" onSubmit={savePot} key={editing?.id ?? 'new-gullak'}>
        <label className="field"><span>Gullak name</span><input name="name" required maxLength={120} defaultValue={editing?.name ?? ''} placeholder="Monthly salary" autoComplete="off" /></label>
        <div className="form-grid"><label className="field"><span>Purpose</span><select name="purpose" required defaultValue={editing?.purpose ?? 'salary'}>{PURPOSES.map((purpose) => <option key={purpose.value} value={purpose.value}>{purpose.label}</option>)}</select></label><label className="field"><span>Target amount</span><input name="target_amount" type="number" inputMode="decimal" min="0.01" max="999999999999.99" step="0.01" required defaultValue={editing?.target_amount ?? ''} placeholder="0.00" /></label></div>
        <div className="field"><span>Target schedule</span><div className="gullak-schedule-toggle" role="group" aria-label="Target schedule"><button type="button" className={targetSchedule === 'monthly' ? 'selected' : ''} onClick={() => setTargetSchedule('monthly')}>Every month</button><button type="button" className={targetSchedule === 'one_time' ? 'selected' : ''} onClick={() => setTargetSchedule('one_time')}>One-time date</button></div></div>
        {targetSchedule === 'monthly' ? <><label className="field"><span>Due day every month</span><select name="target_day" required value={targetDay} onChange={(event) => setTargetDay(event.target.value)}>{TARGET_DAYS.map((day) => <option key={day} value={day}>{ordinal(day)} of every month</option>)}</select></label><div className="gullak-schedule-preview"><span>{ordinal(Number(targetDay))} of every month</span><strong>Next due: {displayDate(schedulePreviewDate)}</strong><small>For shorter months, this moves to the month’s last day.</small></div></> : <label className="field"><span>Target date (optional)</span><input name="target_date" type="date" defaultValue={dateOnly(editing?.target_date)} /></label>}
        <label className="field"><span>Note (optional)</span><textarea name="notes" rows={3} maxLength={1000} defaultValue={editing?.notes ?? ''} placeholder="What are you saving this money for?" /></label>
        {formError && <p className="form-error">{formError}</p>}
        <div className="form-action-row"><button type="button" className="button button-secondary" disabled={saving} onClick={() => setPotForm(null)}>Cancel</button><button type="submit" className="button button-primary" disabled={saving}>{saving ? 'Saving…' : editing ? 'Save changes' : 'Create Gullak'}</button></div>
      </form>
    </Modal>

    <Modal open={movement !== null} title={movement?.type === 'deposit' ? `Add to ${movement?.pot.name ?? 'Gullak'}` : `Take out from ${movement?.pot.name ?? 'Gullak'}`} description={movement ? `Current balance ${money(movement.pot.current_balance, currency)}.` : undefined} onClose={() => !saving && setMovementForm(null)}>
      {movement && <form className="compact-form gullak-form" onSubmit={saveMovement}>
        <label className="field gullak-amount"><span>Amount</span><input name="amount" type="number" inputMode="decimal" min="0.01" max={movement.type === 'withdrawal' ? movement.pot.current_balance : '999999999999.99'} step="0.01" required value={movementAmount} onChange={(event) => setMovementAmount(event.target.value)} placeholder="0.00" autoComplete="off" /></label>
        <div className="gullak-balance-preview"><span>Balance after this</span><strong className={previewBalance < 0 ? 'negative' : ''}>{money(Math.max(previewBalance, 0), currency)}</strong></div>
        <div className="form-grid"><label className="field"><span>{movement.type === 'deposit' ? 'Money came from' : 'Money goes to'}</span><select name="account_type" defaultValue="savings_account"><option value="savings_account">Savings account</option><option value="cash">Cash</option><option value="online">Online account</option><option value="other">Other</option></select></label><label className="field"><span>Business date</span><input name="business_date" type="date" max={today} required defaultValue={today} /></label></div>
        <label className="field"><span>{movement.type === 'withdrawal' ? 'Reason' : 'Note (optional)'}</span><textarea name="note" rows={3} maxLength={1000} required={movement.type === 'withdrawal'} placeholder={movement.type === 'withdrawal' ? 'What was this money taken out for?' : 'Optional transfer note'} /></label>
        {formError && <p className="form-error">{formError}</p>}
        <div className="form-action-row"><button type="button" className="button button-secondary" disabled={saving} onClick={() => setMovementForm(null)}>Cancel</button><button type="submit" className="button button-primary" disabled={saving || Number(movementAmount) <= 0 || (movement.type === 'withdrawal' && Number(movementAmount) > Number(movement.pot.current_balance))}>{saving ? 'Saving…' : movement.type === 'deposit' ? 'Add money' : 'Take out money'}</button></div>
      </form>}
    </Modal>

    <Modal open={history !== null} title={history ? `${history.pot.name} history` : 'Gullak history'} description={history ? `${history.total} recorded movement${history.total === 1 ? '' : 's'}.` : undefined} onClose={() => !historyLoading && setHistory(null)}>
      <div className="gullak-history-list">{historyLoading && !history?.rows.length ? <div className="loading-skeleton" /> : history?.rows.map((row) => <div key={row.id}><span className={row.type === 'deposit' ? 'deposit' : 'withdrawal'}>{row.type === 'deposit' ? <Plus size={15} /> : <Minus size={15} />}</span><div><strong>{row.type === 'deposit' ? 'Money added' : 'Money taken out'}{firstName(row.creator?.name) ? ` by ${firstName(row.creator?.name)}` : ''}</strong><small>{displayDate(row.business_date)}{row.note ? ` · ${row.note}` : ''}</small></div><b className={row.type === 'deposit' ? 'positive' : 'negative'}>{row.type === 'deposit' ? '+' : '−'}{money(row.amount, currency)}<small>Balance {money(row.balance_after, currency)}</small></b></div>)}{!historyLoading && history && !history.rows.length && <p className="gullak-empty">No movements recorded yet.</p>}</div>
      {formError && <p className="form-error">{formError}</p>}
      {history && history.lastPage > 1 && <nav className="gullak-history-pager"><button type="button" className="button button-secondary" disabled={historyLoading || history.page <= 1} onClick={() => void loadHistory(history.pot, history.page - 1)}><ChevronLeft size={15} />Prev</button><span>Page {history.page} of {history.lastPage}</span><button type="button" className="button button-secondary" disabled={historyLoading || history.page >= history.lastPage} onClick={() => void loadHistory(history.pot, history.page + 1)}>Next<ChevronRight size={15} /></button></nav>}
      <div className="form-action-row"><button type="button" className="button button-secondary" disabled={historyLoading} onClick={() => setHistory(null)}>Close</button><button type="button" className="button button-secondary" disabled={historyLoading} onClick={() => history && void loadHistory(history.pot, history.page)}><RefreshCw size={14} className={historyLoading ? 'icon-spin' : ''} />Refresh</button></div>
    </Modal>

    <ConfirmDialog open={deleting !== null} title="Remove this Gullak?" text={deleting && Number(deleting.current_balance) > 0 ? `Take out the remaining ${money(deleting.current_balance, currency)} before removing ${deleting.name}.` : 'Empty Gullaks with history are archived so their records remain available for audit.'} confirmLabel={deleting && Number(deleting.current_balance) > 0 ? 'Close' : 'Remove Gullak'} onClose={() => !saving && setDeleting(null)} onConfirm={() => { if (deleting && Number(deleting.current_balance) <= 0) void deletePot(); else setDeleting(null) }} />
  </section>
}

export default GullakSection
