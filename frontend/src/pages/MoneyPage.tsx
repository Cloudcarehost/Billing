import { ArrowLeftRight, Banknote, BookOpenCheck, Calculator, Check, ChevronLeft, ChevronRight, CircleAlert, CircleCheck, CirclePlus, CreditCard, HandCoins, LoaderCircle, Pencil, Plus, RefreshCw, Search, Trash2, UsersRound, Wallet, WalletCards, X } from 'lucide-react'
import { Fragment, lazy, Suspense, useCallback, useEffect, useRef, useState } from 'react'
import type { FormEvent, ReactNode } from 'react'
import { useSearchParams } from 'react-router-dom'
import { Modal, ConfirmDialog } from '../components/ui/Feedback'
import { useAuth } from '../features/auth/AuthContext'
import { can } from '../features/auth/permissions'
import { api, errorMessage } from '../lib/api'
import type { ApiEnvelope, DailyMoneyRegisterOverview, DailyMoneyRegisterRow, FinanceSummary, LedgerEntry, LedgerEntryFilterOptions, MoneyBreakdown, MoneyTransfer, Paginated } from '../types/api'

const money = (value: string | number | undefined, currency = 'INR') => new Intl.NumberFormat('en-IN', { style: 'currency', currency, maximumFractionDigits: 2 }).format(Number(value ?? 0))
const iso = (date: Date) => {
  const year = date.getFullYear()
  const month = String(date.getMonth() + 1).padStart(2, '0')
  const day = String(date.getDate()).padStart(2, '0')
  return `${year}-${month}-${day}`
}
const addDays = (date: Date, days: number) => {
  const next = new Date(date)
  next.setDate(next.getDate() + days)
  return next
}
const rangeForPeriod = (period: string, today: string): [string, string] => {
  const day = new Date(`${today}T00:00:00`)
  if (Number.isNaN(day.getTime()) || period === 'today') return [today, today]
  if (period === 'week') {
    const weekday = day.getDay()
    const start = addDays(day, weekday === 0 ? -6 : 1 - weekday)
    return [iso(start), iso(addDays(start, 6))]
  }
  if (period === 'month') return [iso(new Date(day.getFullYear(), day.getMonth(), 1)), iso(new Date(day.getFullYear(), day.getMonth() + 1, 0))]
  if (period === 'year') return [`${day.getFullYear()}-01-01`, `${day.getFullYear()}-12-31`]
  return [today, today]
}
const payOn = (value?: string | null) => {
  if (!value) return ''
  const date = new Date(`${value}T00:00:00`)
  if (Number.isNaN(date.getTime())) return value
  return date.toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' })
}
const entryKind = (entry: LedgerEntry) => {
  if (entry.source === 'staff') return 'Salary'
  if (entry.source === 'standing') return 'Fixed bill'
  return entry.type === 'income' ? 'Income' : 'Expense'
}
const firstName = (name?: string | null) => name?.trim().split(/\s+/)[0] ?? ''
const initials = (name: string) => name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]?.toUpperCase()).join('') || 'O'
const isLedger = (entry: LedgerEntry) => entry.editable === true && typeof entry.id === 'number'
const CATEGORIES = ['Groceries', 'Construction', 'Rent', 'Electricity', 'Other']
const ENTRY_PAGE_SIZE = 5
const REGISTER_PAGE_SIZE = 5
const GullakSection = lazy(() => import('../features/finance/GullakSection'))
const registerDate = (value: string, today: string) => {
  const date = new Date(`${value}T00:00:00`)
  const formatted = Number.isNaN(date.getTime()) ? value : date.toLocaleDateString('en-GB')
  return value === today ? `${formatted} (Today)` : formatted
}
function categoryStorageKey(hotelId?: number) {
  return hotelId ? `money-what-for:${hotelId}` : ''
}
function hiddenCategoryStorageKey(hotelId?: number) {
  return hotelId ? `money-what-for-hidden:${hotelId}` : ''
}
function readStoredCategories(hotelId?: number): string[] {
  const key = categoryStorageKey(hotelId)
  if (!key) return []
  try {
    const raw = window.localStorage.getItem(key)
    const parsed = raw ? JSON.parse(raw) as unknown : []
    return Array.isArray(parsed) ? parsed.map((item) => String(item).trim()).filter(Boolean) : []
  } catch {
    return []
  }
}
function readHiddenCategories(hotelId?: number): string[] {
  const key = hiddenCategoryStorageKey(hotelId)
  if (!key) return []
  try {
    const raw = window.localStorage.getItem(key)
    const parsed = raw ? JSON.parse(raw) as unknown : []
    return Array.isArray(parsed) ? parsed.map((item) => String(item).trim()).filter(Boolean) : []
  } catch {
    return []
  }
}
function uniqueCategories(...groups: Array<Iterable<string>>): string[] {
  const seen = new Set<string>()
  const result: string[] = []
  for (const group of groups) {
    for (const item of group) {
      const name = item.trim()
      if (!name) continue
      const key = name.toLowerCase()
      if (seen.has(key)) continue
      seen.add(key)
      result.push(name)
    }
  }
  return result
}

function Heading({ eyebrow, title, text, action }: { eyebrow: string; title: string; text: string; action?: ReactNode }) {
  return <section className="page-heading"><div><p className="eyebrow">{eyebrow}</p><h1>{title}</h1><p>{text}</p></div>{action}</section>
}
function Notice({ error, success }: { error?: string; success?: string }) {
  return <>{error && <p className="form-error form-notice">{error}</p>}{success && <p className="form-success form-notice">{success}</p>}</>
}

function BreakdownCell({ value, currency, unclassifiedLabel = 'Unclassified' }: { value: MoneyBreakdown; currency: string; unclassifiedLabel?: string }) {
  return <span className="money-breakdown"><small><i>Online</i>{money(value.online, currency)}</small><small><i>Cash</i>{money(value.cash, currency)}</small>{Number(value.unclassified) !== 0 && <small className="unclassified"><i>{unclassifiedLabel}</i>{money(value.unclassified, currency)}</small>}<strong><i>Total</i>{money(value.total, currency)}</strong></span>
}

type RegisterPairValue = { online: string | null; cash: string | null; total: string | null; unclassified?: string }
const registerAmount = (value: string | null, currency: string) => value === null ? '—' : money(value, currency)
const amountTone = (value: string | null) => value === null || Number(value) === 0 ? '' : Number(value) < 0 ? 'negative' : 'positive'

function RegisterValueCells({ value, currency, variance = false }: { value: RegisterPairValue; currency: string; variance?: boolean }) {
  return <><td className={variance ? amountTone(value.online) : ''}>{registerAmount(value.online, currency)}</td><td className={variance ? amountTone(value.cash) : ''}>{registerAmount(value.cash, currency)}</td></>
}

function RegisterTotalCell({ value, currency, note, variance = false }: { value: RegisterPairValue; currency: string; note?: ReactNode; variance?: boolean }) {
  return <td colSpan={2} className="register-group-total"><span>Total <strong className={variance ? amountTone(value.total) : ''}>{registerAmount(value.total, currency)}</strong></span>{Number(value.unclassified ?? 0) !== 0 && <small className="register-unclassified">Unclassified {money(value.unclassified, currency)}</small>}{note}</td>
}

function RegisterStatus({ row, currency }: { row: DailyMoneyRegisterRow; currency: string }) {
  if (row.status === 'matched') return <span className="register-status matched"><CircleCheck size={13} />Matched</span>
  if (row.status === 'short') return <span className="register-status short"><CircleAlert size={13} />Missing {money(Math.abs(Number(row.variance.total)), currency)}</span>
  if (row.status === 'over') return <span className="register-status over"><CircleAlert size={13} />Extra {money(row.variance.total ?? 0, currency)}</span>
  if (row.status === 'channel_mismatch') return <span className="register-status mismatch"><CircleAlert size={13} />Channel mismatch</span>
  if (row.status === 'needs_classification') return <span className="register-status classify"><CircleAlert size={13} />Needs classification</span>
  if (row.status === 'partial') return <span className="register-status pending">Partial count</span>
  return <span className="register-status pending">Not entered</span>
}

type EntryForm = LedgerEntry | 'new' | null
type RegisterForm = DailyMoneyRegisterRow | 'new' | null
type TransferForm = MoneyTransfer | 'new' | null

export function MoneyPage() {
  const { session, activeOutletId } = useAuth()
  const [searchParams] = useSearchParams()
  const today = session?.hotel.current_business_date ?? new Date().toISOString().slice(0, 10)
  const linkedFrom = searchParams.get('from') ?? ''
  const linkedTo = searchParams.get('to') ?? ''
  const linkedCategory = (searchParams.get('category') ?? '').trim()
  const linkedRange = Boolean(linkedFrom && linkedTo)
  const [period, setPeriod] = useState(() => linkedRange ? 'custom' : 'month')
  const [from, setFrom] = useState(() => linkedRange ? linkedFrom : rangeForPeriod('month', today)[0])
  const [to, setTo] = useState(() => linkedRange ? linkedTo : rangeForPeriod('month', today)[1])
  const [data, setData] = useState<FinanceSummary | null>(null)
  const [registerData, setRegisterData] = useState<DailyMoneyRegisterOverview | null>(null)
  const [error, setError] = useState('')
  const [success, setSuccess] = useState('')
  const [formError, setFormError] = useState('')
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [entryForm, setEntryForm] = useState<EntryForm>(null)
  const [registerForm, setRegisterForm] = useState<RegisterForm>(null)
  const [transferForm, setTransferForm] = useState<TransferForm>(null)
  const [deletingTransfer, setDeletingTransfer] = useState<MoneyTransfer | null>(null)
  const [countedOnline, setCountedOnline] = useState('')
  const [countedCash, setCountedCash] = useState('')
  const [deleting, setDeleting] = useState<LedgerEntry | null>(null)
  const [entryType, setEntryType] = useState<'expense' | 'income'>('expense')
  const [category, setCategory] = useState('Groceries')
  const [customCategories, setCustomCategories] = useState<string[]>(() => readStoredCategories(session?.hotel.id))
  const [hiddenCategories, setHiddenCategories] = useState<string[]>(() => readHiddenCategories(session?.hotel.id))
  const [addingCategory, setAddingCategory] = useState(false)
  const [newCategory, setNewCategory] = useState('')
  const [managingCategories, setManagingCategories] = useState(false)
  const [editingCategory, setEditingCategory] = useState<string | null>(null)
  const [categoryDraft, setCategoryDraft] = useState('')
  const [entryPage, setEntryPage] = useState(1)
  const [entryRows, setEntryRows] = useState<LedgerEntry[]>([])
  const [entryMeta, setEntryMeta] = useState({ current_page: 1, last_page: 1, per_page: ENTRY_PAGE_SIZE, total: 0 })
  const [entryOptions, setEntryOptions] = useState<LedgerEntryFilterOptions>({ categories: [], creators: [] })
  const [entrySearchInput, setEntrySearchInput] = useState('')
  const [entrySearch, setEntrySearch] = useState('')
  const [entryCreator, setEntryCreator] = useState('')
  const [entryPaymentMethod, setEntryPaymentMethod] = useState('')
  const [entryCategory, setEntryCategory] = useState(linkedCategory)
  const [entryLoading, setEntryLoading] = useState(false)
  const [entryRefreshKey, setEntryRefreshKey] = useState(0)
  const [registerPage, setRegisterPage] = useState(1)
  const requestSeq = useRef(0)
  const entryRequestSeq = useRef(0)
  const entryOptionsRequestSeq = useRef(0)
  const mayManage = can(session, 'finance.manage')
  const currency = session?.hotel.currency_code ?? 'INR'
  const customRange = period === 'custom'
  const query = customRange ? (from && to ? `from=${from}&to=${to}` : '') : `period=${period}`
  const outletQuery = activeOutletId ? `${query}&outlet_id=${activeOutletId}` : query

  const load = useCallback(async () => {
    if (!query) return
    const seq = ++requestSeq.current
    setLoading(true)
    setError('')
    try {
      const [summary, dailyRegister] = await Promise.all([
        api.get<ApiEnvelope<FinanceSummary>>(`/api/v1/finance/summary?${outletQuery}&include_entries=0`),
        api.get<ApiEnvelope<DailyMoneyRegisterOverview>>(`/api/v1/finance/daily-register?${outletQuery}`),
      ])
      if (seq !== requestSeq.current) return
      setData(summary.data.data)
      setFrom(summary.data.data.period.from)
      setTo(summary.data.data.period.to)
      setRegisterData(dailyRegister.data.data)
      setRegisterPage(1)
    } catch (err) {
      if (seq !== requestSeq.current) return
      setError(errorMessage(err))
    } finally {
      if (seq === requestSeq.current) setLoading(false)
    }
  }, [outletQuery, query])
  useEffect(() => { const task = window.setTimeout(() => { void load() }, 0); return () => window.clearTimeout(task) }, [load])
  useEffect(() => {
    const task = window.setTimeout(() => {
      setEntrySearch(entrySearchInput.trim())
      setEntryPage(1)
    }, 300)
    return () => window.clearTimeout(task)
  }, [entrySearchInput])
  useEffect(() => {
    const task = window.setTimeout(() => {
      setEntryCategory(linkedCategory)
      setEntryPage(1)
    }, 0)
    return () => window.clearTimeout(task)
  }, [linkedCategory])

  const loadEntries = useCallback(async () => {
    if (!from || !to) return
    const seq = ++entryRequestSeq.current
    setEntryLoading(true)
    try {
      const response = await api.get<Paginated<LedgerEntry>>('/api/v1/finance/entries', { params: {
        from,
        to,
        outlet_id: activeOutletId ?? undefined,
        paginate: 1,
        per_page: ENTRY_PAGE_SIZE,
        page: entryPage,
        search: entrySearch || undefined,
        created_by: entryCreator || undefined,
        payment_method: entryPaymentMethod || undefined,
        category: entryCategory || undefined,
      } })
      if (seq !== entryRequestSeq.current) return
      setEntryRows(response.data.data)
      setEntryMeta(response.data.meta)
      if (entryPage > response.data.meta.last_page) setEntryPage(Math.max(response.data.meta.last_page, 1))
    } catch (err) {
      if (seq !== entryRequestSeq.current) return
      setError(errorMessage(err))
    } finally {
      if (seq === entryRequestSeq.current) setEntryLoading(false)
    }
  }, [activeOutletId, entryCategory, entryCreator, entryPage, entryPaymentMethod, entrySearch, from, to])

  const loadEntryOptions = useCallback(async () => {
    if (!from || !to) return
    const seq = ++entryOptionsRequestSeq.current
    try {
      const response = await api.get<ApiEnvelope<LedgerEntryFilterOptions>>('/api/v1/finance/entry-filter-options', { params: {
        from,
        to,
        outlet_id: activeOutletId ?? undefined,
      } })
      if (seq === entryOptionsRequestSeq.current) setEntryOptions(response.data.data)
    } catch (err) {
      if (seq === entryOptionsRequestSeq.current) setError(errorMessage(err))
    }
  }, [activeOutletId, from, to])

  useEffect(() => { const task = window.setTimeout(() => { void loadEntries() }, 0); return () => window.clearTimeout(task) }, [entryRefreshKey, loadEntries])
  useEffect(() => { const task = window.setTimeout(() => { void loadEntryOptions() }, 0); return () => window.clearTimeout(task) }, [entryRefreshKey, loadEntryOptions])
  useEffect(() => {
    const task = window.setTimeout(() => {
      setCustomCategories(readStoredCategories(session?.hotel.id))
      setHiddenCategories(readHiddenCategories(session?.hotel.id))
    }, 0)
    return () => window.clearTimeout(task)
  }, [session?.hotel.id])
  function persistCategories(next: string[]) {
    setCustomCategories(next)
    const key = categoryStorageKey(session?.hotel.id)
    if (key) window.localStorage.setItem(key, JSON.stringify(next))
  }
  function persistHiddenCategories(next: string[]) {
    setHiddenCategories(next)
    const key = hiddenCategoryStorageKey(session?.hotel.id)
    if (key) window.localStorage.setItem(key, JSON.stringify(next))
  }
  function rememberCategory(name: string) {
    const trimmed = name.trim()
    if (!trimmed) return
    if (hiddenCategories.some((item) => item.toLowerCase() === trimmed.toLowerCase())) {
      persistHiddenCategories(hiddenCategories.filter((item) => item.toLowerCase() !== trimmed.toLowerCase()))
    }
    const already = uniqueCategories(CATEGORIES, customCategories).some((item) => item.toLowerCase() === trimmed.toLowerCase())
    if (already) return
    persistCategories(uniqueCategories(customCategories, [trimmed]))
  }
  function addCategoryChip() {
    const trimmed = newCategory.trim()
    if (!trimmed) return
    rememberCategory(trimmed)
    setCategory(trimmed)
    setNewCategory('')
    setAddingCategory(false)
  }
  function removeCategoryChip(name: string) {
    const key = name.toLowerCase()
    persistCategories(customCategories.filter((item) => item.toLowerCase() !== key))
    persistHiddenCategories(uniqueCategories(hiddenCategories, [name]))
    if (category.toLowerCase() === key) {
      const next = whatForOptions.find((item) => item.toLowerCase() !== key) ?? ''
      setCategory(next)
    }
    if (editingCategory?.toLowerCase() === key) setEditingCategory(null)
  }
  function startCategoryEdit(name: string) {
    setEditingCategory(name)
    setCategoryDraft(name)
  }
  function saveCategoryEdit() {
    if (!editingCategory) return
    const renamed = categoryDraft.trim()
    if (!renamed) return
    const oldKey = editingCategory.toLowerCase()
    const sameName = renamed.toLowerCase() === oldKey
    if (!sameName) {
      persistCategories(uniqueCategories(customCategories.filter((item) => item.toLowerCase() !== oldKey), [renamed]))
      persistHiddenCategories(uniqueCategories(hiddenCategories.filter((item) => item.toLowerCase() !== renamed.toLowerCase()), [editingCategory]))
      if (category.toLowerCase() === oldKey) setCategory(renamed)
    }
    setEditingCategory(null)
    setCategoryDraft('')
  }

  function selectPeriod(next: string) {
    setPeriod(next)
    setSuccess('')
    setEntryPage(1)
    if (next === 'custom') return
    const [nextFrom, nextTo] = rangeForPeriod(next, today)
    setFrom(nextFrom)
    setTo(nextTo)
  }

  function openEntry(next: EntryForm) {
    const existing = next && next !== 'new' ? next : null
    if (existing && !isLedger(existing)) return
    setEntryType(existing?.type ?? 'expense')
    setCategory(existing?.category ?? 'Groceries')
    if (existing?.category) rememberCategory(existing.category)
    setAddingCategory(false)
    setNewCategory('')
    setManagingCategories(false)
    setEditingCategory(null)
    setFormError('')
    setSuccess('')
    setEntryForm(next)
  }

  function openRegister(next: DailyMoneyRegisterRow) {
    setCountedOnline(next.actual_online ?? '')
    setCountedCash(next.actual_cash ?? '')
    setRegisterForm(next)
    setFormError('')
    setSuccess('')
  }

  async function saveEntry(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const values = new FormData(event.currentTarget)
    const payload = {
      type: entryType,
      category: category.trim() || 'Other',
      amount: Number(values.get('amount')),
      payment_method: String(values.get('payment_method') || 'upi'),
      comment: String(values.get('comment') || '') || null,
      occurred_on: String(values.get('occurred_on')),
    }
    setFormError('')
    setSaving(true)
    try {
      if (entryForm && entryForm !== 'new') await api.put(`/api/v1/finance/entries/${entryForm.id}`, payload)
      else await api.post('/api/v1/finance/entries', payload)
      rememberCategory(payload.category)
      setEntryForm(null)
      setSuccess(entryType === 'income' ? 'Income saved.' : 'Expense saved.')
      setEntryPage(1)
      setEntryRefreshKey((current) => current + 1)
      await load()
    } catch (err) {
      setFormError(errorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  async function saveDailyRegister(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const values = new FormData(event.currentTarget)
    const onlineValue = String(values.get('actual_online') ?? '').trim()
    const cashValue = String(values.get('actual_cash') ?? '').trim()
    if (!onlineValue && !cashValue) {
      setFormError('Enter either the online balance or the cash balance.')
      return
    }
    const payload = {
      business_date: String(values.get('business_date')),
      actual_online: onlineValue ? Number(onlineValue) : null,
      actual_cash: cashValue ? Number(cashValue) : null,
      notes: String(values.get('notes') || '').trim() || null,
    }
    setFormError('')
    setSaving(true)
    try {
      if (registerForm && registerForm !== 'new' && registerForm.register_id) await api.put(`/api/v1/finance/daily-register/${registerForm.register_id}`, payload)
      else await api.post('/api/v1/finance/daily-register', payload)
      setRegisterForm(null)
      setSuccess('Daily cash and online balance saved.')
      await load()
    } catch (err) {
      setFormError(errorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  async function saveTransfer(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    if (!transferForm || saving) return
    const values = new FormData(event.currentTarget)
    const payload = {
      business_date: String(values.get('business_date')),
      direction: String(values.get('direction')),
      amount: Number(values.get('amount')),
      note: String(values.get('note') || '').trim() || null,
    }
    setSaving(true)
    setFormError('')
    try {
      if (transferForm === 'new') await api.post('/api/v1/finance/transfers', payload)
      else await api.patch(`/api/v1/finance/transfers/${transferForm.id}`, payload)
      setTransferForm(null)
      setSuccess('Cash/online transfer saved.')
      await load()
    } catch (err) {
      setFormError(errorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  async function deleteTransfer() {
    if (!deletingTransfer || saving) return
    setSaving(true)
    try {
      await api.delete(`/api/v1/finance/transfers/${deletingTransfer.id}`)
      setDeletingTransfer(null)
      setSuccess('Transfer deleted.')
      await load()
    } catch (err) {
      setDeletingTransfer(null)
      setError(errorMessage(err))
    } finally {
      setSaving(false)
    }
  }

  async function deleteEntry() {
    if (!deleting || !isLedger(deleting)) return
    setError('')
    try {
      await api.delete(`/api/v1/finance/entries/${deleting.id}`)
      setSuccess('Entry deleted.')
      setDeleting(null)
      setEntryRefreshKey((current) => current + 1)
      await load()
    } catch (err) {
      setError(errorMessage(err))
      setDeleting(null)
    }
  }

  const editingEntry = entryForm && entryForm !== 'new' ? entryForm : null
  const editingRegister = registerForm && registerForm !== 'new' ? registerForm : null
  const editingTransfer = transferForm && transferForm !== 'new' ? transferForm : null
  const previewOnlineVariance = editingRegister && countedOnline !== '' ? Number(countedOnline) - Number(editingRegister.system_closing.online) : null
  const previewCashVariance = editingRegister && countedCash !== '' ? Number(countedCash) - Number(editingRegister.system_closing.cash) : null
  const previewTotalVariance = previewOnlineVariance !== null && previewCashVariance !== null
    ? previewOnlineVariance + previewCashVariance - Number(editingRegister?.system_closing.unclassified ?? 0)
    : null
  const entries = entryRows
  const entryPages = Math.max(1, entryMeta.last_page)
  const currentEntryPage = Math.min(entryMeta.current_page, entryPages)
  const entryFrom = entryMeta.total ? (currentEntryPage - 1) * entryMeta.per_page + 1 : 0
  const entryTo = Math.min(currentEntryPage * entryMeta.per_page, entryMeta.total)
  const entryFilterCount = [entrySearch, entryCreator, entryPaymentMethod, entryCategory].filter(Boolean).length
  const hiddenCategoryKeys = new Set(hiddenCategories.map((item) => item.toLowerCase()))
  const whatForOptions = uniqueCategories(CATEGORIES, customCategories, entryOptions.categories).filter((item) => !hiddenCategoryKeys.has(item.toLowerCase()))
  const registerRows = registerData?.rows ?? []
  const registerPages = Math.max(1, Math.ceil(registerRows.length / REGISTER_PAGE_SIZE))
  const currentRegisterPage = Math.min(registerPage, registerPages)
  const pagedRegisterRows = registerRows.slice((currentRegisterPage - 1) * REGISTER_PAGE_SIZE, currentRegisterPage * REGISTER_PAGE_SIZE)
  const registerFrom = registerRows.length ? (currentRegisterPage - 1) * REGISTER_PAGE_SIZE + 1 : 0
  const registerTo = Math.min(currentRegisterPage * REGISTER_PAGE_SIZE, registerRows.length)
  const calculation = registerData?.calculation
  const surplusNegative = Number(data?.remaining ?? 0) < 0

  function clearEntryFilters() {
    setEntrySearchInput('')
    setEntrySearch('')
    setEntryCreator('')
    setEntryPaymentMethod('')
    setEntryCategory('')
    setEntryPage(1)
  }

  return <div className="money-page">
    <Heading eyebrow="MONEY" title="Earnings and daily balances" text="Track billed net sales, expenses, and each outlet's verified cash and online closing balance." action={<div className="heading-actions">{mayManage && <button className="button button-primary" type="button" onClick={() => openEntry('new')}><CirclePlus size={16} />Add expense</button>}</div>} />
    <section className="report-filter-bar">
      <label className="field"><span>Period</span><select value={period} onChange={(event) => selectPeriod(event.target.value)} aria-label="Period"><option value="today">Today</option><option value="week">This week</option><option value="month">This month</option><option value="year">This year</option><option value="custom">Custom dates</option></select></label>
      <label className="field"><span>From</span><input type="date" value={from} disabled={!customRange} readOnly={!customRange} onChange={(event) => { if (!customRange) return; setFrom(event.target.value); setEntryPage(1) }} /></label>
      <label className="field"><span>To</span><input type="date" value={to} disabled={!customRange} readOnly={!customRange} onChange={(event) => { if (!customRange) return; setTo(event.target.value); setEntryPage(1) }} /></label>
      <button className="button button-secondary" type="button" disabled={loading} onClick={() => { setEntryRefreshKey((current) => current + 1); void load() }}><RefreshCw size={15} className={loading ? 'icon-spin' : ''} />{loading ? 'Refreshing…' : 'Refresh'}</button>
    </section>
    <Notice error={error} success={success} />
    {linkedCategory && entryCategory.toLowerCase() === linkedCategory.toLowerCase() && <p className="reports-drilldown-note">Showing recorded entries for <strong>{linkedCategory}</strong>.</p>}
    {loading && (!data || !registerData) ? <section className="dashboard-metrics">{['one', 'two', 'three', 'four'].map((key) => <div key={key} className="loading-skeleton metric-skeleton" />)}</section> : data && registerData && <>
      <section className="dashboard-metrics money-register-kpis">
        <article className="dashboard-metric blue"><span><WalletCards size={18} /></span><small>Payments received</small><strong>{money(registerData.summary.collections, currency)}</strong><em>Cash and online collections, less refunds</em></article>
        <article className="dashboard-metric amber"><span><HandCoins size={18} /></span><small>Total Expenses</small><strong>{money(registerData.summary.expenses, currency)}</strong><em>(Cash {money(registerData.summary.expense_methods.cash, currency)} · Online {money(registerData.summary.expense_methods.online, currency)}{Number(registerData.summary.expense_methods.unspecified) > 0 ? ` · Unspecified ${money(registerData.summary.expense_methods.unspecified, currency)}` : ''})</em></article>
        <article className="dashboard-metric blue"><span><Banknote size={18} /></span><small>Other income</small><strong>{money(data.other_income, currency)}</strong><em>Other income recorded in this period</em></article>
        <article className={`dashboard-metric ${surplusNegative ? 'red' : 'green'}`}><span><Wallet size={18} /></span><small>Surplus</small><strong className={surplusNegative ? 'negative' : ''}>{money(data.remaining, currency)}</strong><em>Billed and other income, less all period expenses</em></article>
      </section>
      <section className="data-card daily-register-card">
        <div className="data-card-heading daily-register-heading"><BookOpenCheck size={20} /><div className="daily-register-title"><h2>Daily Cash &amp; Online Register</h2><small>Compare system-calculated balances with the money actually counted at closing.</small></div><div className="daily-register-balances" aria-label="Latest verified closing balances"><span><CreditCard size={15} /><small>Online</small><strong>{registerData.summary.actual_online === null ? 'Not entered' : money(registerData.summary.actual_online, currency)}</strong></span><span><Banknote size={15} /><small>Cash</small><strong>{registerData.summary.actual_cash === null ? 'Not entered' : money(registerData.summary.actual_cash, currency)}</strong></span></div>{mayManage && <div className="daily-register-actions"><button className="button button-secondary" type="button" onClick={() => { setTransferForm('new'); setFormError(''); setSuccess('') }}><ArrowLeftRight size={16} />Transfer money</button><button className="button button-primary" type="button" onClick={() => { const todayRow = registerRows.find((row) => row.business_date === today); if (todayRow) openRegister(todayRow) }}><Plus size={16} />Add Daily Entry</button></div>}</div>
        <div className="data-table daily-register-desktop"><table className="report-table daily-register-table"><thead><tr className="register-group-head"><th rowSpan={2} className="register-date-head">Date</th><th colSpan={2} className="opening">Opening Balance</th><th colSpan={2} className="received">Received Today</th><th colSpan={2} className="expenses">Expenses Today</th><th colSpan={2} className="system">System Closing</th><th colSpan={2} className="counted">Counted Closing</th><th colSpan={2} className="variance">Variance</th><th rowSpan={2}>Status</th><th rowSpan={2}>Actions</th></tr><tr className="register-channel-head"><th>Online</th><th>Cash</th><th>Online</th><th>Cash</th><th>Online</th><th>Cash</th><th>Online</th><th>Cash</th><th>Online</th><th>Cash</th><th>Online</th><th>Cash</th></tr></thead><tbody>
          {pagedRegisterRows.map((row) => <Fragment key={row.business_date}>
            <tr className={`register-value-row${row.business_date === today ? ' register-today' : ''}`}>
              <td rowSpan={2} className="register-date-cell"><strong>{registerDate(row.business_date, today)}</strong>{row.notes ? <small title={row.notes}>{row.notes}</small> : null}</td>
              <RegisterValueCells value={row.opening} currency={currency} />
              <RegisterValueCells value={row.received} currency={currency} />
              <RegisterValueCells value={row.expenses_breakdown} currency={currency} />
              <RegisterValueCells value={row.system_closing} currency={currency} />
              <RegisterValueCells value={row.counted_closing} currency={currency} />
              <RegisterValueCells value={row.variance} currency={currency} variance />
              <td rowSpan={2} className="register-status-cell"><RegisterStatus row={row} currency={currency} /></td>
              <td rowSpan={2} className="register-action-cell">{mayManage && <button className="row-action register-edit" type="button" title={row.register_id ? `Edit ${registerDate(row.business_date, today)}` : `Add ${registerDate(row.business_date, today)}`} aria-label={row.register_id ? `Edit ${registerDate(row.business_date, today)}` : `Add ${registerDate(row.business_date, today)}`} onClick={() => openRegister(row)}>{row.register_id ? <Pencil size={16} /> : <Plus size={16} />}</button>}</td>
            </tr>
            <tr className={`register-total-row${row.business_date === today ? ' register-today' : ''}`}>
              <RegisterTotalCell value={row.opening} currency={currency} />
              <RegisterTotalCell value={row.received} currency={currency} note={Number(row.other_income) !== 0 ? <small>+ {money(row.other_income, currency)} other income</small> : undefined} />
              <RegisterTotalCell value={row.expenses_breakdown} currency={currency} />
              <RegisterTotalCell value={row.system_closing} currency={currency} note={(Number(row.transfers_breakdown.cash_to_online) !== 0 || Number(row.transfers_breakdown.online_to_cash) !== 0) ? <small className="transfer-note">Includes internal transfer</small> : undefined} />
              <RegisterTotalCell value={row.counted_closing} currency={currency} />
              <RegisterTotalCell value={row.variance} currency={currency} variance />
            </tr>
          </Fragment>)}
          {!pagedRegisterRows.length && <tr><td colSpan={15} className="empty-row">No dates are available for this period.</td></tr>}
        </tbody></table></div>
        <div className="daily-register-mobile">{pagedRegisterRows.map((row) => <article className={row.business_date === today ? 'register-today' : ''} key={row.business_date}><header><div><strong>{registerDate(row.business_date, today)}</strong>{row.notes && <small>{row.notes}</small>}</div><RegisterStatus row={row} currency={currency} /></header><section><div><h4>Opening</h4><BreakdownCell value={row.opening} currency={currency} /></div><div><h4>Received today</h4><BreakdownCell value={row.received} currency={currency} /></div><div><h4>Expenses today</h4><BreakdownCell value={row.expenses_breakdown} currency={currency} /></div><div><h4>System closing</h4><BreakdownCell value={row.system_closing} currency={currency} /></div><div><h4>Counted closing</h4><span className="money-breakdown counted"><small><i>Online</i>{row.counted_closing.online === null ? '—' : money(row.counted_closing.online, currency)}</small><small><i>Cash</i>{row.counted_closing.cash === null ? '—' : money(row.counted_closing.cash, currency)}</small><strong><i>Total</i>{row.counted_closing.total === null ? '—' : money(row.counted_closing.total, currency)}</strong></span></div><div><h4>Variance</h4><span className="money-breakdown variance"><small><i>Online</i>{row.variance.online === null ? '—' : money(row.variance.online, currency)}</small><small><i>Cash</i>{row.variance.cash === null ? '—' : money(row.variance.cash, currency)}</small><strong><i>Total</i>{row.variance.total === null ? '—' : money(row.variance.total, currency)}</strong></span></div></section>{mayManage && <button className="button button-secondary" type="button" onClick={() => openRegister(row)}>{row.register_id ? <Pencil size={15} /> : <Plus size={15} />}{row.register_id ? 'Edit closing count' : 'Add closing count'}</button>}</article>)}</div>
        <nav className="money-pager daily-register-pager" aria-label="Daily register pages"><span>Showing {registerFrom}–{registerTo} of {registerRows.length} entries</span><div><button type="button" className="button button-secondary" disabled={currentRegisterPage <= 1} onClick={() => setRegisterPage(currentRegisterPage - 1)}><ChevronLeft size={16} />Prev</button><span>Page {currentRegisterPage} of {registerPages}</span><button type="button" className="button button-secondary" disabled={currentRegisterPage >= registerPages} onClick={() => setRegisterPage(currentRegisterPage + 1)}>Next<ChevronRight size={16} /></button></div></nav>
      </section>
      {calculation && <section className="data-card daily-calculation-card"><div className="data-card-heading"><Calculator size={19} /><h2>{calculation.business_date === today ? "Today's" : 'Daily'} Reconciliation ({registerDate(calculation.business_date, today).replace(' (Today)', '')})</h2></div><div className="reconciliation-summary"><div><h4>System closing</h4><BreakdownCell value={calculation.system_closing} currency={currency} /></div><div><h4>Counted closing</h4><span className="money-breakdown counted"><small><i>Online</i>{calculation.counted_closing.online === null ? 'Not entered' : money(calculation.counted_closing.online, currency)}</small><small><i>Cash</i>{calculation.counted_closing.cash === null ? 'Not entered' : money(calculation.counted_closing.cash, currency)}</small><strong><i>Total</i>{calculation.counted_closing.total === null ? '—' : money(calculation.counted_closing.total, currency)}</strong></span></div><div><h4>Variance</h4><span className="money-breakdown variance"><small><i>Online</i>{calculation.variance.online === null ? '—' : money(calculation.variance.online, currency)}</small><small><i>Cash</i>{calculation.variance.cash === null ? '—' : money(calculation.variance.cash, currency)}</small><strong><i>Total</i>{calculation.variance.total === null ? '—' : money(calculation.variance.total, currency)}</strong></span></div><RegisterStatus row={calculation} currency={currency} /></div></section>}
      {registerData.transfers.length > 0 && <section className="data-card money-transfer-history"><div className="data-card-heading"><ArrowLeftRight size={19} /><h2>Internal cash/online transfers</h2><span>{registerData.transfers.length}</span></div><div className="data-list">{registerData.transfers.map((transfer) => <div className="data-row" key={transfer.id}><div><strong>{transfer.direction === 'cash_to_online' ? 'Cash → Online' : 'Online → Cash'}{firstName(transfer.creator?.name) && <span className="money-entry-creator"> (by {firstName(transfer.creator?.name)})</span>}</strong><small>{payOn(transfer.business_date)}{transfer.note ? ` · ${transfer.note}` : ''}</small></div><b>{money(transfer.amount, currency)}</b>{mayManage && <span className="row-actions"><button type="button" className="row-action" title="Edit transfer" onClick={() => { setTransferForm(transfer); setFormError('') }}><Pencil size={17} /></button><button type="button" className="row-action danger" title="Delete transfer" onClick={() => setDeletingTransfer(transfer)}><Trash2 size={17} /></button></span>}</div>)}</div></section>}
      <section className="data-card money-entries">
        <div className="data-card-heading"><HandCoins size={19} /><h2>Entries</h2>{entryFilterCount > 0 && <b className="money-filter-count">{entryFilterCount} filter{entryFilterCount === 1 ? '' : 's'}</b>}<span>{entryMeta.total ? `${entryFrom}–${entryTo} of ${entryMeta.total}` : 0}</span></div>
        <div className="money-entry-filters">
          <label className="field money-entry-search"><span>Search</span><div><Search size={16} /><input value={entrySearchInput} onChange={(event) => setEntrySearchInput(event.target.value)} placeholder="What for, comment, or name…" aria-label="Search entries by category, comment, or added-by name" />{entryLoading && <LoaderCircle size={16} className="icon-spin" aria-label="Searching entries" />}</div></label>
          <label className="field"><span>Added by</span><select value={entryCreator} onChange={(event) => { setEntryCreator(event.target.value); setEntryPage(1) }}><option value="">All users</option>{entryOptions.creators.map((creator) => <option value={creator.id} key={creator.id}>{creator.name}</option>)}</select></label>
          <label className="field"><span>Payment</span><select value={entryPaymentMethod} onChange={(event) => { setEntryPaymentMethod(event.target.value); setEntryPage(1) }}><option value="">All modes</option><option value="upi">UPI / Online</option><option value="cash">Cash</option><option value="unspecified">Unspecified</option></select></label>
          <label className="field"><span>What for</span><select value={entryCategory} onChange={(event) => { setEntryCategory(event.target.value); setEntryPage(1) }}><option value="">All categories</option>{entryOptions.categories.map((option) => <option key={option} value={option}>{option}</option>)}</select></label>
          <button className="button button-secondary money-clear-filters" type="button" disabled={entryFilterCount === 0 || entryLoading} onClick={clearEntryFilters}><X size={15} />Clear</button>
        </div>
        <div className={`data-list money-entry-results${entryLoading ? ' is-loading' : ''}`} aria-busy={entryLoading}>{entries.map((entry) => <div className="data-row money-entry-row" key={String(entry.id)}><div><strong>{entry.category}{firstName(entry.creator?.name) && <span className="money-entry-creator"> (by {firstName(entry.creator?.name)})</span>}</strong><small>{payOn(entry.occurred_on)} · {entryKind(entry)}{entry.comment ? ` · ${entry.comment}` : ''}</small></div><span className={`money-entry-method ${entry.payment_method ?? 'unspecified'}`}>{entry.payment_method === 'cash' ? 'Cash' : entry.payment_method === 'upi' ? 'UPI' : 'Unspecified'}</span><b className={entry.type === 'income' ? 'positive' : 'negative'}>{entry.type === 'income' ? '+' : '−'}{money(entry.amount, currency)}</b>{mayManage && isLedger(entry) && <span className="row-actions"><button className="row-action" type="button" title="Edit entry" onClick={() => openEntry(entry)}><Pencil size={18} /></button><button className="row-action danger" type="button" title="Delete entry" onClick={() => setDeleting(entry)}><Trash2 size={18} /></button></span>}</div>)}{!entries.length && !entryLoading && <p className="empty-row">{entryFilterCount ? 'No entries match these filters.' : 'No entries were recorded in this period.'}</p>}</div>
        {entryMeta.total > ENTRY_PAGE_SIZE && <nav className="money-pager" aria-label="Entries pages">
          <button type="button" className="button button-secondary" disabled={entryLoading || currentEntryPage <= 1} onClick={() => setEntryPage(currentEntryPage - 1)}><ChevronLeft size={16} />Prev</button>
          <span>Page {currentEntryPage} of {entryPages}</span>
          <button type="button" className="button button-secondary" disabled={entryLoading || currentEntryPage >= entryPages} onClick={() => setEntryPage(currentEntryPage + 1)}>Next<ChevronRight size={16} /></button>
        </nav>}
      </section>
      {data.owner_expenses.length > 0 && <section className="owner-expense-section" aria-labelledby="owner-expense-heading">
        <div className="owner-expense-heading"><UsersRound size={19} /><div><h2 id="owner-expense-heading">Owner expenses</h2><p>Recorded expense entries for the selected period and outlet. Other income is excluded.</p></div></div>
        <div className="owner-expense-grid">{data.owner_expenses.map((owner) => <article className="owner-expense-card" key={owner.user_id}>
          <header><span aria-hidden="true">{initials(owner.name)}</span><div><small>Owner</small><h3>{owner.name}</h3></div></header>
          <div className="owner-expense-total"><small>Total spent</small><strong>{money(owner.total, currency)}</strong></div>
          <dl><div><dt>Online</dt><dd>{money(owner.online, currency)}</dd></div><div><dt>Cash</dt><dd>{money(owner.cash, currency)}</dd></div>{Number(owner.unclassified) !== 0 && <div className="unclassified"><dt>Unclassified</dt><dd>{money(owner.unclassified, currency)}</dd></div>}</dl>
        </article>)}</div>
      </section>}
      <Suspense fallback={<section className="gullak-section" aria-label="Loading Gullak savings"><div className="gullak-loading"><div className="loading-skeleton" /><div className="loading-skeleton" /><div className="loading-skeleton" /></div></section>}><GullakSection /></Suspense>
    </>}
    <Modal open={entryForm !== null} title={editingEntry ? 'Edit entry' : 'Add expense'} description="Type the amount, pick what it was for, and add a short comment. Date defaults to today." onClose={() => !saving && setEntryForm(null)}>
      <form key={String(editingEntry?.id ?? 'new-entry')} className="compact-form money-form" onSubmit={saveEntry}>
        <div className="money-type-toggle" role="group" aria-label="Entry type">
          <button type="button" className={entryType === 'expense' ? 'selected' : ''} onClick={() => setEntryType('expense')}>Expense</button>
          <button type="button" className={entryType === 'income' ? 'selected' : ''} onClick={() => setEntryType('income')}>Other income</button>
        </div>
        <label className="field money-amount-field"><span>Amount</span><input name="amount" type="number" inputMode="decimal" min="0.01" step="0.01" required autoComplete="off" enterKeyHint="next" defaultValue={editingEntry?.amount ?? ''} placeholder="0.00" /></label>
        <label className="field"><span>{entryType === 'income' ? 'Received via' : 'Paid via'}</span><select name="payment_method" required defaultValue={editingEntry?.payment_method ?? 'upi'}><option value="upi">UPI / Online</option><option value="cash">Cash</option></select></label>
        <div className="field"><span className="money-category-heading">What for<button type="button" onClick={() => { setManagingCategories((current) => !current); setEditingCategory(null) }}>{managingCategories ? 'Done' : 'Manage'}</button></span>
          <div className="money-chips" role="group" aria-label="What for">
            {whatForOptions.map((item) => editingCategory?.toLowerCase() === item.toLowerCase()
              ? <span className="money-chip-edit" key={item}>
                  <input value={categoryDraft} onChange={(event) => setCategoryDraft(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); saveCategoryEdit() } }} maxLength={80} aria-label={`Rename ${item}`} autoFocus />
                  <button type="button" className="money-chip-icon save" title="Save category name" aria-label={`Save renamed ${item}`} disabled={!categoryDraft.trim()} onClick={saveCategoryEdit}><Check size={14} /></button>
                  <button type="button" className="money-chip-icon" title="Cancel editing" aria-label={`Cancel editing ${item}`} onClick={() => setEditingCategory(null)}><X size={14} /></button>
                </span>
              : <span className={`money-chip${category.toLowerCase() === item.toLowerCase() ? ' selected' : ''}`} key={item}>
                  <button type="button" className="money-chip-select" onClick={() => setCategory(item)}>{item}</button>
                  {managingCategories && <span className="money-chip-controls">
                    <button type="button" className="money-chip-icon" title={`Rename ${item}`} aria-label={`Rename ${item}`} onClick={() => startCategoryEdit(item)}><Pencil size={13} /></button>
                    <button type="button" className="money-chip-icon danger" title={`Remove ${item}`} aria-label={`Remove ${item}`} onClick={() => removeCategoryChip(item)}><Trash2 size={13} /></button>
                  </span>}
                </span>)}
            {addingCategory
              ? <span className="money-chip-add">
                  <input value={newCategory} onChange={(event) => setNewCategory(event.target.value)} onKeyDown={(event) => { if (event.key === 'Enter') { event.preventDefault(); addCategoryChip() } }} placeholder="New category" maxLength={80} autoComplete="off" autoFocus />
                  <button type="button" className="button button-primary" disabled={!newCategory.trim()} onClick={addCategoryChip}>Add</button>
                  <button type="button" className="button button-secondary" onClick={() => { setAddingCategory(false); setNewCategory('') }}>Cancel</button>
                </span>
              : <button type="button" className="money-chip-new" onClick={() => setAddingCategory(true)}><Plus size={14} />Add</button>}
          </div>
          <input name="category" value={category} onChange={(event) => setCategory(event.target.value)} required placeholder="Or type a category" autoComplete="off" />
        </div>
        <label className="field"><span>Comment</span><textarea name="comment" rows={2} defaultValue={editingEntry?.comment ?? ''} placeholder="Bought oil, vegetables…" enterKeyHint="done" /></label>
        <label className="field"><span>Date</span><input name="occurred_on" type="date" required defaultValue={editingEntry?.occurred_on ?? today} /></label>
        {formError && <p className="form-error form-notice">{formError}</p>}
        <div className="form-action-row">
          <button className="button button-primary button-touch" type="submit" disabled={saving}>{saving ? 'Saving…' : (editingEntry ? 'Save' : 'Save expense')}</button>
          <button className="button button-secondary button-touch" type="button" disabled={saving} onClick={() => setEntryForm(null)}>Close</button>
        </div>
      </form>
    </Modal>
    <Modal open={registerForm !== null} title={editingRegister?.register_id ? 'Edit counted closing balance' : 'Add counted closing balance'} description="Enter the money actually present at closing. The system balance and variance are calculated automatically." onClose={() => !saving && setRegisterForm(null)}>
      <form key={`${editingRegister?.business_date ?? 'new'}-${editingRegister?.register_id ?? 0}`} className="compact-form money-form daily-register-form" onSubmit={saveDailyRegister}>
        <label className="field"><span>Business date</span><input name="business_date" type="date" max={today} required defaultValue={editingRegister?.business_date ?? today} /></label>
        {editingRegister && <section className="daily-count-preview"><div><h4>System closing</h4><BreakdownCell value={editingRegister.system_closing} currency={currency} /></div><div><h4>Live variance</h4><span className="money-breakdown variance"><small><i>Online</i>{previewOnlineVariance === null ? '—' : money(previewOnlineVariance, currency)}</small><small><i>Cash</i>{previewCashVariance === null ? '—' : money(previewCashVariance, currency)}</small><strong><i>Total</i>{previewTotalVariance === null ? '—' : money(previewTotalVariance, currency)}</strong></span></div></section>}
        <div className="form-grid">
          <label className="field money-amount-field"><span>Counted online balance</span><input name="actual_online" type="number" inputMode="decimal" min="0" max="999999999999.99" step="0.01" value={countedOnline} onChange={(event) => setCountedOnline(event.target.value)} placeholder="Not counted yet" autoComplete="off" /></label>
          <label className="field money-amount-field"><span>Counted cash in hand</span><input name="actual_cash" type="number" inputMode="decimal" min="0" max="999999999999.99" step="0.01" value={countedCash} onChange={(event) => setCountedCash(event.target.value)} placeholder="Not counted yet" autoComplete="off" /></label>
        </div>
        <small className="daily-register-hint">Enter at least one balance. You can add the other one later by editing this entry.</small>
        <label className="field"><span>Note (optional)</span><textarea name="notes" rows={3} maxLength={1000} defaultValue={editingRegister?.notes ?? ''} placeholder="Reason for any shortage, excess, or correction" /></label>
        {formError && <p className="form-error form-notice">{formError}</p>}
        <div className="form-action-row"><button className="button button-primary button-touch" type="submit" disabled={saving}>{saving ? 'Saving…' : 'Save daily entry'}</button><button className="button button-secondary button-touch" type="button" disabled={saving} onClick={() => setRegisterForm(null)}>Close</button></div>
      </form>
    </Modal>
    <Modal open={transferForm !== null} title={editingTransfer ? 'Edit internal transfer' : 'Transfer between cash and online'} description="Record money moved between cash and an online account. This changes the channel balances, not the overall total." onClose={() => !saving && setTransferForm(null)}>
      <form key={editingTransfer?.id ?? 'new-transfer'} className="compact-form money-form money-transfer-form" onSubmit={saveTransfer}>
        <label className="field"><span>Direction</span><select name="direction" required defaultValue={editingTransfer?.direction ?? 'cash_to_online'}><option value="cash_to_online">Cash → Online</option><option value="online_to_cash">Online → Cash</option></select></label>
        <label className="field money-amount-field"><span>Amount</span><input name="amount" type="number" inputMode="decimal" min="0.01" max="999999999999.99" step="0.01" required defaultValue={editingTransfer?.amount ?? ''} placeholder="0.00" autoComplete="off" /></label>
        <label className="field"><span>Business date</span><input name="business_date" type="date" max={today} required defaultValue={editingTransfer?.business_date?.slice(0, 10) ?? today} /></label>
        <label className="field"><span>Note (optional)</span><textarea name="note" rows={3} maxLength={1000} defaultValue={editingTransfer?.note ?? ''} placeholder="For example: deposited cash into bank" /></label>
        {formError && <p className="form-error form-notice">{formError}</p>}
        <div className="form-action-row"><button className="button button-primary button-touch" type="submit" disabled={saving}>{saving ? 'Saving…' : 'Save transfer'}</button><button className="button button-secondary button-touch" type="button" disabled={saving} onClick={() => setTransferForm(null)}>Close</button></div>
      </form>
    </Modal>
    <ConfirmDialog open={Boolean(deleting)} title="Delete this entry?" text="This removes the recorded expense or other-income entry." confirmLabel="Delete entry" onClose={() => setDeleting(null)} onConfirm={() => void deleteEntry()} />
    <ConfirmDialog open={Boolean(deletingTransfer)} title="Delete this transfer?" text="This removes the cash/online movement and recalculates affected daily balances." confirmLabel="Delete transfer" onClose={() => setDeletingTransfer(null)} onConfirm={() => void deleteTransfer()} />
  </div>
}
