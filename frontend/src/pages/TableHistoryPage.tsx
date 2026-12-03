import { Banknote, BookOpenCheck, CheckCircle2, ChevronLeft, ChevronRight, CircleAlert, Clock3, History, LoaderCircle, Package, ReceiptText, RefreshCw, Search, Send, UtensilsCrossed, XCircle } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import type { FormEvent, ReactNode } from 'react'
import { NavLink, useSearchParams } from 'react-router-dom'
import { Modal } from '../components/ui/Feedback'
import { useAuth } from '../features/auth/AuthContext'
import { useRestaurantRealtime } from '../features/realtime/useRestaurantRealtime'
import { api, errorMessage } from '../lib/api'
import { money, readable } from './opsShared'
import type { ApiEnvelope, DiningSessionTimeline, DiningSessionTimelineEvent, Paginated, TableSessionHistoryRow } from '../types/api'

type EventView = { title: string; detail?: string; tone: string; icon: ReactNode }

function TablesTabs() {
  return <nav className="table-view-tabs" aria-label="Table views"><NavLink to="/app/tables" end><UtensilsCrossed size={15} />Live tables</NavLink><NavLink to="/app/tables/history"><History size={15} />Recent activity</NavLink></nav>
}

function itemsText(value: unknown) {
  if (!Array.isArray(value)) return ''
  return value.map((item) => {
    if (!item || typeof item !== 'object') return ''
    const row = item as Record<string, unknown>
    return `${row.quantity ?? ''} × ${row.name ?? row.item_name ?? 'Item'}`.trim()
  }).filter(Boolean).join(', ')
}

function eventView(event: DiningSessionTimelineEvent, currency: string): EventView {
  const data = event.event_data ?? {}
  const actor = event.actor?.name ? ` by ${event.actor.name}` : ''
  const items = itemsText(data.items)
  const item = data.item_name ? `${data.quantity ?? ''} × ${String(data.item_name)}`.trim() : ''
  const amount = data.amount !== undefined ? money(String(data.amount), currency) : ''
  const method = data.payment_method ? ` by ${readable(String(data.payment_method))}` : ''
  const views: Record<string, EventView> = {
    'session.opened': { title: `Table opened${actor}`, detail: data.guest_count ? `${data.guest_count} guests` : undefined, tone: 'blue', icon: <UtensilsCrossed size={15} /> },
    'session.waiter_assigned': { title: `Waiter assigned${actor}`, detail: String(data.waiter_name ?? ''), tone: 'blue', icon: <UtensilsCrossed size={15} /> },
    'session.tables_merged': { title: `Tables merged${actor}`, detail: data.primary_table_name ? `Main table: ${data.primary_table_name}` : undefined, tone: 'blue', icon: <UtensilsCrossed size={15} /> },
    'session.table_unmerged': { title: `Table separated${actor}`, detail: String(data.table_name ?? ''), tone: 'blue', icon: <UtensilsCrossed size={15} /> },
    'session.table_shifted': { title: `Table shifted${actor}`, detail: `${data.source_table_name ?? 'Previous table'} → ${data.target_table_name ?? 'New table'}`, tone: 'blue', icon: <UtensilsCrossed size={15} /> },
    'order.added': { title: `Order added${actor}`, detail: items, tone: 'blue', icon: <ReceiptText size={15} /> },
    'order.sent_to_kitchen': { title: `Sent to kitchen${actor}`, detail: items, tone: 'amber', icon: <Send size={15} /> },
    'item.preparing': { title: `Preparation started${actor}`, detail: item, tone: 'amber', icon: <Clock3 size={15} /> },
    'item.ready': { title: `Item ready${actor}`, detail: item, tone: 'amber', icon: <CheckCircle2 size={15} /> },
    'item.served': { title: `Item served${actor}`, detail: item, tone: 'green', icon: <CheckCircle2 size={15} /> },
    'item.completed': { title: `Kitchen item completed${actor}`, detail: items || item, tone: 'green', icon: <CheckCircle2 size={15} /> },
    'item.cancelled': { title: `Item cancelled${actor}`, detail: [item, data.reason].filter(Boolean).join(' · '), tone: 'red', icon: <XCircle size={15} /> },
    'bill.requested': { title: `Bill requested${actor}`, tone: 'purple', icon: <ReceiptText size={15} /> },
    'bill.discount_applied': { title: `Discount applied${actor}`, detail: data.discount_amount !== undefined ? money(String(data.discount_amount), currency) : undefined, tone: 'purple', icon: <ReceiptText size={15} /> },
    'bill.minimum_applied': { title: `Minimum table bill applied${actor}`, detail: data.minimum_bill_target !== undefined ? `Target ${money(String(data.minimum_bill_target), currency)} · Charge ${money(String(Number(data.minimum_bill_charge ?? 0) + Number(data.minimum_bill_tax_amount ?? 0)), currency)}` : undefined, tone: 'purple', icon: <ReceiptText size={15} /> },
    'bill.minimum_waived': { title: `Minimum table bill waived${actor}`, detail: data.minimum_bill_target !== undefined ? `Target ${money(String(data.minimum_bill_target), currency)}` : undefined, tone: 'amber', icon: <ReceiptText size={15} /> },
    'invoice.created': { title: `Invoice created${actor}`, detail: `${data.invoice_number ?? ''}${data.total_amount !== undefined ? ` · ${money(String(data.total_amount), currency)}` : ''}${Number(data.minimum_bill_charge ?? 0) + Number(data.minimum_bill_tax_amount ?? 0) > 0 ? ` · Minimum charge ${money(String(Number(data.minimum_bill_charge ?? 0) + Number(data.minimum_bill_tax_amount ?? 0)), currency)}` : ''}`, tone: 'purple', icon: <BookOpenCheck size={15} /> },
    'invoice.kept_pending': { title: `Balance kept pending${actor}`, detail: `${data.balance_amount !== undefined ? money(String(data.balance_amount), currency) : ''}${data.assigned_to_name ? ` against ${data.assigned_to_name}` : ''}`, tone: 'purple', icon: <CircleAlert size={15} /> },
    'invoice.pending_settled': { title: `Pending balance settled${actor}`, detail: amount, tone: 'green', icon: <Banknote size={15} /> },
    'invoice.voided': { title: `Invoice voided${actor}`, detail: `${data.invoice_number ?? ''}${data.reason ? ` · ${data.reason}` : ''}`, tone: 'red', icon: <XCircle size={15} /> },
    'invoice.reopened': { title: `Invoice reopened for correction${actor}`, detail: `${data.invoice_number ?? ''}${data.reason ? ` · ${data.reason}` : ''}`, tone: 'amber', icon: <RefreshCw size={15} /> },
    'payment.received': { title: `${amount} received${method}${actor}`, detail: `${data.invoice_number ?? ''}${data.balance_amount !== undefined ? ` · ${money(String(data.balance_amount), currency)} remaining` : ''}`, tone: 'green', icon: <Banknote size={15} /> },
    'payment.refunded': { title: `${amount} refunded${actor}`, detail: `${data.invoice_number ?? ''}${data.reason ? ` · ${data.reason}` : ''}`, tone: 'red', icon: <Banknote size={15} /> },
    'session.closed': { title: `Table closed${actor}`, detail: data.reason ? readable(String(data.reason)) : undefined, tone: 'green', icon: <CheckCircle2 size={15} /> },
    'session.closed_without_sale': { title: `Table closed without sale${actor}`, detail: String(data.reason ?? ''), tone: 'red', icon: <XCircle size={15} /> },
    'session.parcel_cancelled': { title: `Parcel cancelled${actor}`, tone: 'red', icon: <Package size={15} /> },
  }
  return views[event.event_type] ?? { title: `${readable(event.event_type)}${actor}`, tone: 'neutral', icon: <History size={15} /> }
}

export default function TableHistoryPage() {
  const { session, activeOutletId } = useAuth()
  const [urlParams] = useSearchParams()
  const [rows, setRows] = useState<TableSessionHistoryRow[]>([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0 })
  const [page, setPage] = useState(1)
  const [statusFilter, setStatusFilter] = useState('')
  const [search, setSearch] = useState('')
  const [appliedSearch, setAppliedSearch] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [detail, setDetail] = useState<DiningSessionTimeline | null>(null)
  const [detailLoading, setDetailLoading] = useState(false)
  const openedFromUrl = useRef(false)
  const refreshTimer = useRef<number | null>(null)
  const timezone = session?.hotel.timezone || 'Asia/Kolkata'
  const currency = session?.hotel.currency_code || 'INR'

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      const response = await api.get<Paginated<TableSessionHistoryRow>>('/api/v1/table-session-history', { params: { q: appliedSearch || undefined, status: statusFilter || undefined, outlet_id: activeOutletId ?? undefined, page, per_page: 15 } })
      setRows(response.data.data); setMeta(response.data.meta)
    } catch (requestError) { setError(errorMessage(requestError)) } finally { setLoading(false) }
  }, [activeOutletId, appliedSearch, page, statusFilter])

  const loadDetail = useCallback(async (sessionId: number, quiet = false) => {
    if (!quiet) setDetailLoading(true)
    try {
      const response = await api.get<ApiEnvelope<DiningSessionTimeline>>(`/api/v1/dining-sessions/${sessionId}/timeline`)
      setDetail(response.data.data)
    } catch (requestError) { setError(errorMessage(requestError)); if (!quiet) setDetail(null) } finally { if (!quiet) setDetailLoading(false) }
  }, [])

  useEffect(() => { const task = window.setTimeout(() => { void load() }, 0); return () => window.clearTimeout(task) }, [load])
  useEffect(() => {
    const sessionId = Number(urlParams.get('session'))
    if (!openedFromUrl.current && sessionId > 0) { openedFromUrl.current = true; void loadDetail(sessionId) }
  }, [loadDetail, urlParams])
  useEffect(() => () => { if (refreshTimer.current) window.clearTimeout(refreshTimer.current) }, [])
  useRestaurantRealtime({ outletId: activeOutletId, onUpdate: (event) => {
    const openSessionId = detail?.session.id
    if (!openSessionId || (event.type !== 'connection_restored' && event.session_id !== openSessionId)) return
    if (refreshTimer.current) window.clearTimeout(refreshTimer.current)
    refreshTimer.current = window.setTimeout(() => { void loadDetail(openSessionId, true) }, event.type === 'connection_restored' ? 0 : 350)
  } })

  const submitSearch = (event: FormEvent) => { event.preventDefault(); setPage(1); setAppliedSearch(search.trim()) }
  const dateTime = (value?: string | null) => value ? new Intl.DateTimeFormat('en-IN', { dateStyle: 'medium', timeStyle: 'short', timeZone: timezone }).format(new Date(value)) : 'Still open'
  const timeOnly = (value: string) => new Intl.DateTimeFormat('en-IN', { hour: 'numeric', minute: '2-digit', timeZone: timezone }).format(new Date(value))

  return <section className="table-history-page">
    <div className="page-heading"><div><p className="eyebrow">TABLES · LAST 7 BUSINESS DAYS</p><h1>Recent table activity</h1><p>Investigate orders, kitchen progress, billing handoffs and payments without loading extra data in Billing.</p></div><button type="button" className="button button-secondary" disabled={loading} onClick={() => void load()}><RefreshCw size={15} className={loading ? 'spin' : ''} />Refresh</button></div>
    <TablesTabs />
    <section className="data-card table-history-card">
      <form className="table-history-toolbar" onSubmit={submitSearch}><label className="table-history-search"><Search size={16} /><input value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Table, item, staff or invoice…" /><button type="submit">Search</button></label><select aria-label="Filter by session status" value={statusFilter} onChange={(event) => { setStatusFilter(event.target.value); setPage(1) }}><option value="">All statuses</option><option value="occupied">Open</option><option value="pending_bill">Pending bill</option><option value="closed">Closed</option></select></form>
      {error && <p className="form-error table-history-error">{error}</p>}
      {loading ? <div className="table-history-loading"><LoaderCircle className="spin" size={24} />Loading recent activity…</div> : rows.length ? <div className="table-history-list">{rows.map((row) => <button type="button" key={row.id} onClick={() => void loadDetail(row.id)}><span className={`table-history-icon ${row.service_type}`}>{row.service_type === 'parcel' ? <Package size={18} /> : <UtensilsCrossed size={18} />}</span><span className="table-history-main"><strong>{row.display_name}</strong><small>{row.outlet?.name ?? 'Outlet'} · {dateTime(row.opened_at)} → {dateTime(row.closed_at)}</small><em>{row.waiter?.name ?? 'No waiter'} · {row.guest_count} guest{row.guest_count === 1 ? '' : 's'} · {row.event_count} events</em></span><span className="table-history-bill">{row.invoice ? <><strong>{money(row.invoice.total_amount, currency)}</strong><small>{row.invoice.invoice_number}</small></> : <><strong>{readable(row.status)}</strong><small>{row.financial_details_visible ? 'No final invoice' : 'Operational view'}</small></>}</span><span className={`complaint-status ${row.status === 'closed' ? 'green' : row.status === 'pending_bill' ? 'amber' : 'blue'}`}>{row.status === 'occupied' ? 'Open' : readable(row.status)}</span></button>)}</div> : <div className="empty-state table-history-empty"><History size={30} /><h2>No recent sessions</h2><p>No matching table or parcel activity exists in the latest seven business days.</p></div>}
      <nav className="table-history-pager" aria-label="History pages"><span>{meta.total ? `Page ${meta.current_page} of ${meta.last_page} · ${meta.total} sessions` : 'No sessions'}</span><div><button type="button" className="button button-secondary" disabled={page <= 1 || loading} onClick={() => setPage((current) => current - 1)}><ChevronLeft size={15} />Prev</button><button type="button" className="button button-secondary" disabled={page >= meta.last_page || loading} onClick={() => setPage((current) => current + 1)}>Next<ChevronRight size={15} /></button></div></nav>
    </section>
    <Modal open={detailLoading || Boolean(detail)} title={detail?.session.display_name ?? 'Loading timeline…'} description={detail ? `${dateTime(detail.session.opened_at)} · ${detail.retention.from} to ${detail.retention.to}` : undefined} onClose={() => { if (!detailLoading) setDetail(null) }}><div className="table-timeline-detail">{detailLoading && !detail ? <div className="table-history-loading"><LoaderCircle className="spin" size={24} />Loading timeline…</div> : detail ? <><section className="table-timeline-summary"><span><small>Status</small><strong>{readable(detail.session.status)}</strong></span><span><small>Waiter</small><strong>{detail.session.waiter?.name ?? 'Not assigned'}</strong></span><span><small>Guests</small><strong>{detail.session.guest_count}</strong></span>{detail.invoice && <span><small>Invoice</small><strong>{detail.invoice.invoice_number}</strong></span>}</section>{!detail.financial_details_visible && <p className="timeline-privacy-note">Operational activity only. Billing details require Billing view permission.</p>}<div className="table-timeline">{detail.events.length ? detail.events.map((event) => { const view = eventView(event, currency); return <article key={event.id} className={view.tone}><time>{timeOnly(event.occurred_at)}</time><i>{view.icon}</i><span><strong>{view.title}</strong>{view.detail && <small>{view.detail}</small>}</span></article> }) : <p className="empty-row">No timeline events were retained for this session.</p>}</div></> : null}</div></Modal>
  </section>
}
