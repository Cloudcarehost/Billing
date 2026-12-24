import { Check, Clock3, RefreshCw, X } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import { PromptDialog, Toast } from '../components/ui/Feedback'
import { useAuth } from '../features/auth/AuthContext'
import { canCancelItem } from '../features/auth/permissions'
import { useRestaurantRealtime } from '../features/realtime/useRestaurantRealtime'
import { api, errorMessage } from '../lib/api'
import type { ApiEnvelope, KitchenStation, LiveTicket, OrderItem } from '../types/api'
import { ConnectionState, elapsedHm, isDirectBillOutlet, money, unwrap, useElapsedClock, useOperationalRefresh } from './opsShared'
import { applyKitchenQueue } from '../features/realtime/applyRestaurantEvent'
import { playFloorSound, soundFor, unlockFloorAlert } from '../features/notifications/floorAlerts'
import { qtyLabel } from '../lib/billLines'
import { KitchenQueueSummary } from '../components/KitchenQueueSummary'
import type { KitchenQuantity } from '../components/KitchenQueueSummary'

type KitchenItem = OrderItem & { order?: { id: number; ticket_number: string; round_number: number; sent_at?: string; creator?: { name: string }; dining_session?: { id: number; dining_table?: { name: string; code: string } } } }
type LiveItemDone = { completed_item_id: number; ticket_complete: boolean; queue_ticket?: LiveTicket; done_ticket?: LiveTicket }

function groupKitchenTickets(items: KitchenItem[]) {
  return items.map((item) => [item])
}

function asLiveTicket(value: unknown): LiveTicket | null {
  if (!value || typeof value !== 'object' || !('id' in value)) return null
  const ticket = value as LiveTicket
  return typeof ticket.id === 'number' && Array.isArray(ticket.items) && ticket.items.length > 0 ? ticket : null
}

export function KitchenPage() {
  const { session, activeOutletId } = useAuth()
  const directBill = isDirectBillOutlet(session?.outlets, activeOutletId)
  const [stations, setStations] = useState<KitchenStation[]>([])
  const [stationId, setStationId] = useState<number | null>(null)
  const [items, setItems] = useState<KitchenItem[]>([])
  const [filter, setFilter] = useState<'all' | 'pending' | 'preparing' | 'ready'>('all')
  const [tab, setTab] = useState<'queue' | 'done'>('queue')
  const [queue, setQueue] = useState<LiveTicket[]>([])
  const [done, setDone] = useState<LiveTicket[]>([])
  const [error, setError] = useState('')
  const [notice, setNotice] = useState('')
  const [busyId, setBusyId] = useState<number | null>(null)
  const [busyLiveItemId, setBusyLiveItemId] = useState<number | null>(null)
  const [cancelTarget, setCancelTarget] = useState<KitchenItem | null>(null)
  const seenTicketIds = useRef<Set<number> | null>(null)
  const clock = useElapsedClock()
  const [summary, setSummary] = useState<{ scope: string; rows: KitchenQuantity[] } | null>(null)
  const [summaryUpdating, setSummaryUpdating] = useState(true)
  const [summaryFailed, setSummaryFailed] = useState<string | null>(null)
  const refreshTimer = useRef<number | undefined>(undefined)
  const requestGeneration = useRef(0)
  const summaryScope = directBill ? `outlet:${activeOutletId ?? 'default'}` : `station:${stationId}`
  useEffect(() => {
    const unlock = () => { void unlockFloorAlert() }
    window.addEventListener('pointerdown', unlock, { once: true })
    window.addEventListener('keydown', unlock, { once: true })
    return () => {
      window.removeEventListener('pointerdown', unlock)
      window.removeEventListener('keydown', unlock)
    }
  }, [])
  const loadStations = useCallback(async () => { if (directBill) { setStations([]); setStationId(null); setItems([]); return } try { const result = unwrap(await api.get<ApiEnvelope<KitchenStation[]>>('/api/v1/kitchen-stations', { params: { outlet_id: activeOutletId } })); setStations(result); setStationId((current) => current && result.some((station) => station.id === current) ? current : result[0]?.id ?? null) } catch (requestError) { setError(errorMessage(requestError)) } }, [activeOutletId, directBill])
  const loadQueue = useCallback(async () => {
    if (directBill || !stationId) { if (directBill) setItems([]); return }
    window.clearTimeout(refreshTimer.current)
    const generation = ++requestGeneration.current
    setSummaryUpdating(true)
    try {
      const result = unwrap(await api.get<ApiEnvelope<{ items: KitchenItem[]; summary: KitchenQuantity[] }>>(`/api/v1/kitchen-stations/${stationId}/queue`))
      if (generation !== requestGeneration.current) return
      setItems(result.items)
      setSummary({ scope: summaryScope, rows: result.summary })
      setSummaryFailed(null)
    } catch (requestError) { if (generation === requestGeneration.current) { setError(errorMessage(requestError)); setSummaryFailed(summaryScope) } }
    finally { if (generation === requestGeneration.current) setSummaryUpdating(false) }
  }, [stationId, directBill, summaryScope])
  const loadLiveBoard = useCallback(async () => {
    if (!directBill) { setQueue([]); setDone([]); return }
    window.clearTimeout(refreshTimer.current)
    const generation = ++requestGeneration.current
    setSummaryUpdating(true)
    try {
      const result = unwrap(await api.get<ApiEnvelope<{ queue: LiveTicket[]; done: LiveTicket[]; summary: KitchenQuantity[] }>>('/api/v1/live-board', { params: { outlet_id: activeOutletId } }))
      if (generation !== requestGeneration.current) return
      setQueue(result.queue)
      setDone(result.done)
      setSummary({ scope: summaryScope, rows: result.summary })
      setSummaryFailed(null)
    } catch (requestError) { if (generation === requestGeneration.current) { setError(errorMessage(requestError)); setSummaryFailed(summaryScope) } }
    finally { if (generation === requestGeneration.current) setSummaryUpdating(false) }
  }, [directBill, activeOutletId, summaryScope])
  const scheduleRefresh = useCallback(() => {
    ++requestGeneration.current // Do not let an older HTTP response overwrite a live update.
    setSummaryUpdating(true)
    window.clearTimeout(refreshTimer.current)
    refreshTimer.current = window.setTimeout(() => { void (directBill ? loadLiveBoard() : loadQueue()) }, 300)
  }, [directBill, loadLiveBoard, loadQueue])
  useEffect(() => () => { ++requestGeneration.current; window.clearTimeout(refreshTimer.current) }, [scheduleRefresh])
  useEffect(() => { const task = window.setTimeout(() => void loadStations(), 0); return () => window.clearTimeout(task) }, [loadStations])
  useEffect(() => { const task = window.setTimeout(() => void loadQueue(), 0); return () => window.clearTimeout(task) }, [loadQueue])
  useEffect(() => { const task = window.setTimeout(() => void loadLiveBoard(), 0); return () => window.clearTimeout(task) }, [loadLiveBoard])
  useEffect(() => { seenTicketIds.current = null }, [stationId, directBill])
  useEffect(() => {
    if (seenTicketIds.current) {
      const arrived = items.filter((item) => item.status === 'pending' && !seenTicketIds.current!.has(item.id))
      if (arrived.length) playFloorSound(soundFor(session?.hotel, 'kitchen'))
    }
    seenTicketIds.current = new Set(items.map((item) => item.id))
  }, [items, session])
  const station = stations.find((entry) => entry.id === stationId)
  const { status } = useRestaurantRealtime({ outletId: station?.outlet_id ?? activeOutletId, stationId: directBill ? null : stationId, onUpdate: (event) => {
    if (['order_sent', 'live_ticket_done', 'live_item_done', 'item_cancelled', 'item_preparing', 'item_ready', 'item_served', 'invoice_created', 'invoice_reopened', 'table_closed', 'table_shifted', 'tables_merged'].includes(event.type ?? '')) scheduleRefresh()
    if (event.type === 'outlet_flow_changed') {
      void loadStations(); void loadQueue(); void loadLiveBoard(); return
    }
    if (directBill) {
      if (event.type === 'connection_restored' || event.type === 'item_cancelled' || event.type === 'table_shifted' || event.type === 'invoice_reopened') { void loadLiveBoard(); return }
      if (event.type === 'invoice_created' && event.session_id) {
        setQueue((current) => current.filter((ticket) => ticket.session_id !== event.session_id))
        return
      }
      if (event.type === 'table_closed' && event.session_id) {
        setQueue((current) => current.filter((ticket) => ticket.session_id !== event.session_id))
        setDone((current) => current.filter((ticket) => ticket.session_id !== event.session_id))
        return
      }
      if (event.type === 'order_sent') {
        const liveTicket = event.data?.live_ticket
        if (liveTicket === null) return
        const ticket = asLiveTicket(liveTicket)
        if (!ticket) { void loadLiveBoard(); return }
        setQueue((current) => current.some((entry) => entry.id === ticket.id) ? current : [...current, ticket])
        setNotice('New order on the live board.')
        return
      }
      if (event.type === 'live_ticket_done') {
        const ticket = asLiveTicket(event.data?.live_ticket)
        if (!ticket) { void loadLiveBoard(); return }
        setQueue((current) => current.filter((entry) => entry.id !== ticket.id))
        setDone((current) => [ticket, ...current.filter((entry) => entry.id !== ticket.id)])
        return
      }
      if (event.type === 'live_item_done') {
        const queueTicket = asLiveTicket(event.data?.queue_ticket)
        const doneTicket = asLiveTicket(event.data?.done_ticket)
        if (queueTicket) setQueue((current) => current.map((entry) => entry.id === queueTicket.id ? queueTicket : entry))
        else if (event.order_id) setQueue((current) => current.filter((entry) => entry.id !== event.order_id))
        if (doneTicket) setDone((current) => [doneTicket, ...current.filter((entry) => entry.id !== doneTicket.id)])
      }
      return
    }
    if (event.type === 'table_shifted') { void loadQueue(); return }
    if (event.type === 'order_sent') setNotice('New kitchen ticket received.')
    if (event.type === 'connection_restored') { void loadQueue(); return }
    setItems((current) => {
      const result = applyKitchenQueue(current, event, stationId)
      if (!result.handled) { void loadQueue(); return current }
      return result.items
    })
  } })
  useOperationalRefresh(directBill ? loadLiveBoard : loadQueue, status)
  const transition = async (item: KitchenItem, nextStatus: 'preparing' | 'ready') => {
    scheduleRefresh()
    setBusyId(item.id); setError('')
    setItems((current) => current.map((entry) => entry.id === item.id ? { ...entry, status: nextStatus, ...(nextStatus === 'ready' ? { ready_at: new Date().toISOString() } : { preparing_at: new Date().toISOString() }) } : entry))
    try { const updated = unwrap(await api.post<ApiEnvelope<KitchenItem>>(`/api/v1/order-items/${item.id}/kitchen-status`, { status: nextStatus })); setItems((current) => current.map((entry) => entry.id === item.id ? { ...entry, ...updated } : entry)); scheduleRefresh() } catch (requestError) { setError(errorMessage(requestError)); await loadQueue() } finally { setBusyId(null) }
  }
  const cancel = (item: KitchenItem) => { setCancelTarget(item) }
  const confirmKitchenCancel = async (reason: string) => {
    const item = cancelTarget
    if (!item) return
    setCancelTarget(null); setBusyId(item.id); setError('')
    try { await api.post(`/api/v1/order-items/${item.id}/cancel`, { reason }); scheduleRefresh(); setNotice(`${item.item_name} cancelled.`); setItems((current) => current.filter((entry) => entry.id !== item.id)) } catch (requestError) { setError(errorMessage(requestError)); await loadQueue() } finally { setBusyId(null) }
  }
  const markTrackedDone = async (ticket: LiveTicket) => {
    scheduleRefresh()
    setBusyId(ticket.id); setError('')
    setQueue((current) => current.filter((entry) => entry.id !== ticket.id))
    setDone((current) => [{ ...ticket, tracked_done_at: new Date().toISOString() }, ...current.filter((entry) => entry.id !== ticket.id)])
    try { unwrap(await api.post<ApiEnvelope<LiveTicket>>(`/api/v1/orders/${ticket.id}/track-done`)); scheduleRefresh(); setNotice(`${ticket.table_name} marked done.`) } catch (requestError) { setError(errorMessage(requestError)); await loadLiveBoard() } finally { setBusyId(null) }
  }
  const markLiveItemDone = async (ticket: LiveTicket, item: LiveTicket['items'][number]) => {
    scheduleRefresh()
    setBusyLiveItemId(item.id); setError('')
    try {
      const result = unwrap(await api.post<ApiEnvelope<LiveItemDone>>(`/api/v1/order-items/${item.id}/track-done`))
      if (result.queue_ticket) setQueue((current) => current.map((entry) => entry.id === ticket.id ? result.queue_ticket! : entry))
      else setQueue((current) => current.filter((entry) => entry.id !== ticket.id))
      if (result.done_ticket) setDone((current) => [result.done_ticket!, ...current.filter((entry) => entry.id !== ticket.id)])
      scheduleRefresh(); setNotice(`${item.item_name} marked done.`)
    } catch (requestError) { setError(errorMessage(requestError)); await loadLiveBoard() } finally { setBusyLiveItemId(null) }
  }
  const columns: Array<{ key: 'pending' | 'preparing' | 'ready'; label: string }> = [{ key: 'pending', label: 'New' }, { key: 'preparing', label: 'Preparing' }, { key: 'ready', label: 'Ready' }]
  const visible = filter === 'all' ? items : items.filter((item) => item.status === filter)
  const board = tab === 'queue' ? queue : done
  return <section className="kitchen-page">
    <div className="page-heading"><div><p className="eyebrow">KITCHEN DISPLAY SYSTEM</p><h1>{directBill ? 'Live board' : 'Kitchen queue'}</h1><p>{directBill ? 'Only kitchen-preparation items appear here. Billing and item status stay unchanged.' : 'Only items routed to this station appear here.'}</p></div><ConnectionState status={status} /></div>
    {directBill ? <>
      <div className="kitchen-toolbar"><div className="station-tabs"><button type="button" className={tab === 'queue' ? 'selected' : ''} onClick={() => setTab('queue')}>In queue<span>{queue.length}</span></button><button type="button" className={tab === 'done' ? 'selected' : ''} onClick={() => setTab('done')}>Done<span>{done.length}</span></button></div><button type="button" className="icon-refresh" onClick={() => void loadLiveBoard()}><RefreshCw size={16} /></button></div>
      {tab === 'queue' && <KitchenQueueSummary key={summaryScope} rows={summary?.scope === summaryScope ? summary.rows : null} updating={(summaryUpdating || summary?.scope !== summaryScope) && summaryFailed !== summaryScope} failed={summaryFailed === summaryScope} />}
      <div className="live-board">{!board.length ? <div className="empty-state"><h2>{tab === 'queue' ? 'Nothing in queue' : 'Nothing done yet'}</h2><p>{tab === 'queue' ? 'New kitchen-preparation items appear here as soon as they are added to a bill.' : 'Tickets marked done show here for 3 hours, or until the bill is paid.'}</p></div> : board.map((ticket) => <article className={`kitchen-ticket ${tab === 'done' ? 'live-ticket-done' : ''}`} key={ticket.id}><header><div><strong>{ticket.table_name}</strong><small>{ticket.ticket_number}{ticket.creator_name ? ` · ${ticket.creator_name}` : ''} · {ticket.items.length} item{ticket.items.length > 1 ? 's' : ''}</small></div><span className="ticket-age"><Clock3 size={13} />{elapsedHm(ticket.sent_at, clock) ?? '0h 00m'}</span></header><div className="kitchen-ticket-items">{ticket.items.map((item) => <section key={item.id} className="kitchen-ticket-item"><div className="ticket-item">{tab === 'queue' && <button type="button" className="live-item-done" disabled={busyLiveItemId === item.id || busyId === ticket.id} title={`Mark ${item.item_name} done`} aria-label={`Mark ${item.item_name} done`} onClick={() => void markLiveItemDone(ticket, item)}><Check size={15} /></button>}<b>{qtyLabel(Number(item.quantity))} ×</b><span className="ticket-item-copy"><strong>{item.item_name}</strong><small>{item.serving_size ? `${item.serving_size} · ` : ''}{money(item.unit_price, session?.hotel.currency_code)}</small></span></div></section>)}</div>{tab === 'queue' && <footer className="live-ticket-actions"><button type="button" className="button button-primary" disabled={busyId === ticket.id || busyLiveItemId !== null} onClick={() => void markTrackedDone(ticket)}><Check size={14} />{busyId === ticket.id ? 'Saving…' : 'Done all'}</button></footer>}</article>)}</div>
    </> : <>
    <div className="kitchen-toolbar"><div className="station-tabs">{stations.map((entry) => <button type="button" key={entry.id} onClick={() => setStationId(entry.id)} className={entry.id === stationId ? 'selected' : ''}>{entry.name}</button>)}</div><div className="status-filters"><button type="button" className={filter === 'all' ? 'selected' : ''} onClick={() => setFilter('all')}>All</button>{columns.map((column) => <button type="button" key={column.key} className={filter === column.key ? 'selected' : ''} onClick={() => setFilter(column.key)}>{column.label}</button>)}<button type="button" className="icon-refresh" onClick={() => void loadQueue()}><RefreshCw size={16} /></button></div></div>
    <KitchenQueueSummary key={summaryScope} rows={summary?.scope === summaryScope ? summary.rows : null} updating={(summaryUpdating || summary?.scope !== summaryScope) && summaryFailed !== summaryScope} failed={summaryFailed === summaryScope} />
    <div className="kitchen-columns">{columns.map((column) => { const columnItems = visible.filter((item) => item.status === column.key); return <section key={column.key}><h2>{column.label}<span>{columnItems.length}</span></h2><div className="kitchen-tickets">{groupKitchenTickets(columnItems).map((ticketItems) => <KitchenTicket key={`${column.key}-${ticketItems[0].id}`} items={ticketItems} now={clock} busyId={busyId} allowsCancel={(item) => canCancelItem(session, item)} onTransition={transition} onCancel={cancel} />)}</div></section> })}</div>
    </>}
    <PromptDialog open={Boolean(cancelTarget)} title={`Cancel 1 × ${cancelTarget?.item_name ?? 'item'}`} description="Only this portion is cancelled. Other quantities of the same dish stay on the board." label="Required reason" type="textarea" minLength={3} confirmLabel="Cancel this portion" busy={busyId === cancelTarget?.id} onClose={() => setCancelTarget(null)} onConfirm={(reason) => void confirmKitchenCancel(reason)} />
    <Toast message={error || notice} tone={error ? 'error' : 'success'} onDismiss={() => { setNotice(''); setError('') }} />
  </section>
}

function KitchenTicket({ items, now, busyId, allowsCancel, onTransition, onCancel }: { items: KitchenItem[]; now: number; busyId: number | null; allowsCancel: (item: KitchenItem) => boolean; onTransition: (item: KitchenItem, status: 'preparing' | 'ready') => void; onCancel: (item: KitchenItem) => void }) {
  const first = items[0]
  const status = first.status
  const timestamps = items.map((item) => status === 'ready' ? item.ready_at : status === 'preparing' ? item.preparing_at : item.order?.sent_at).filter((timestamp): timestamp is string => Boolean(timestamp)).map((timestamp) => new Date(timestamp).getTime())
  const relevantTime = timestamps.length ? (status === 'ready' ? Math.max(...timestamps) : Math.min(...timestamps)) : null
  const minutes = relevantTime ? Math.max(0, Math.floor((now - relevantTime) / 60000)) : 0
  return <article className={`kitchen-ticket ${status !== 'ready' && minutes >= 15 ? 'delayed' : ''}`}><header><div><strong>{first.order?.dining_session?.dining_table?.name ?? 'Table'}</strong><small>{first.order?.ticket_number ?? 'Ticket'} · {first.order?.creator?.name ?? 'Waiter'} · {items.length} item{items.length > 1 ? 's' : ''}</small></div><span className="ticket-age"><Clock3 size={13} />{status === 'ready' ? `Ready ${minutes}m` : `${minutes}m`}</span></header><div className="kitchen-ticket-items">{items.map((item) => { const busy = busyId === item.id; const action = item.status === 'pending' ? ['Start prep', 'preparing'] : item.status === 'preparing' ? ['Mark ready', 'ready'] : null; return <section key={item.id} className="kitchen-ticket-item"><div className="ticket-item"><b>{item.quantity} ×</b><strong>{item.item_name}</strong></div>{item.kitchen_note && <p className="kitchen-note">{item.kitchen_note}</p>}<footer>{action ? <button type="button" className="button button-primary" disabled={busy} onClick={() => onTransition(item, action[1] as 'preparing' | 'ready')}><Check size={14} />{busy ? 'Updating…' : action[0]}</button> : <span className="ready-label"><Check size={14} />Ready for service</span>}{allowsCancel(item) && <button type="button" className="text-danger" disabled={busy} title={item.status === 'pending' ? 'Cancel this item' : 'Cancelling prepared food records wastage'} onClick={() => onCancel(item)}><X size={14} />Cancel</button>}</footer></section> })}</div></article>
}
