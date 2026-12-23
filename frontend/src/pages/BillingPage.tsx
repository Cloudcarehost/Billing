import { CircleAlert, CircleDollarSign, History, Keyboard, ListPlus, Plus, ReceiptText, Undo2, X } from 'lucide-react'
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { InvoiceReceiptPanel } from '../components/InvoiceReceiptPanel'
import { Modal, Toast } from '../components/ui/Feedback'
import { useAuth } from '../features/auth/AuthContext'
import { can, canCancelItem } from '../features/auth/permissions'
import { idempotencyHeaders, useRestaurantRealtime } from '../features/realtime/useRestaurantRealtime'
import { api, errorMessage } from '../lib/api'
import type { ApiEnvelope, DiningSession, DiningTable, Invoice, OrderItem } from '../types/api'
import { groupBillLines, qtyLabel, statusSummary, takeExcludeUnits, type BillLineGroup } from '../lib/billLines'
import { openThermalReceiptWindow, printThermalReceipt, printsOnCustomerBill, writeThermalReceipt } from '../lib/thermalReceipt'
import { ConnectionState, compareTables, elapsedHm, isDirectBillOutlet, isParcelTable, isPrimaryMergedTable, mergedTableLabel, money, readable, sessionCanTakeOrders, sessionDisplayName, unwrap, useElapsedClock, useOperationalRefresh, value } from './opsShared'
import { applyTableEvent } from '../features/realtime/applyRestaurantEvent'
import { useBillingShortcuts } from '../features/billing/useBillingShortcuts'

const unfinishedKitchenItems = (items: OrderItem[]) => items.filter((item) => item.service_route === 'kitchen' && item.status !== 'cancelled' && !item.tracked_done_at)
const kitchenAttentionCount = (diningSession?: DiningSession | null) => diningSession?.kitchen_attention_count ?? unfinishedKitchenItems(diningSession?.orders?.flatMap((order) => order.items) ?? []).reduce((sum, item) => sum + Number(item.quantity), 0)

export function BillingPage() {
  const { session, activeOutletId } = useAuth()
  const navigate = useNavigate()
  const [params] = useSearchParams()
  const requestedSessionId = Number(params.get('session')) || null
  const requestedTableId = Number(params.get('table')) || null
  const clock = useElapsedClock()
  const [tables, setTables] = useState<DiningTable[]>([])
  const [owners, setOwners] = useState<Array<{ id: number; name: string }>>([])
  const [selectedSession, setSelectedSession] = useState<DiningSession | null>(null)
  const [invoice, setInvoice] = useState<Invoice | null>(null)
  const [discount, setDiscount] = useState('')
  const [discountPercent, setDiscountPercent] = useState('')
  const lastDiscountField = useRef<'amount' | 'percent'>('amount')
  const [chargedToUserId, setChargedToUserId] = useState('')
  const [closeWithoutSaleOpen, setCloseWithoutSaleOpen] = useState(false)
  const [closeWithoutSaleReason, setCloseWithoutSaleReason] = useState('')
  const [excludeTarget, setExcludeTarget] = useState<{ group: BillLineGroup<OrderItem>; quantity: string } | null>(null)
  const [addTarget, setAddTarget] = useState<{ group: BillLineGroup<OrderItem>; quantity: string } | null>(null)
  const [attentionGroupKey, setAttentionGroupKey] = useState<string | null>(null)
  const [guest, setGuest] = useState({ customer_name: '', customer_phone: '', customer_email: '', customer_gstin: '' })
  const [busy, setBusy] = useState(false)
  const [notice, setNotice] = useState('')
  const [error, setError] = useState('')
  const selectedBillingSessionId = selectedSession?.id
  const loadTables = useCallback(async () => {
    try {
      const result = unwrap(await api.get<ApiEnvelope<DiningTable[]>>('/api/v1/tables/status', { params: { outlet_id: activeOutletId } }))
      setTables(result)
    } catch (requestError) { setError(errorMessage(requestError)) }
  }, [activeOutletId])
  useEffect(() => {
    const task = window.setTimeout(() => {
      void api.get<ApiEnvelope<Array<{ id: number; name: string }>>>('/api/v1/billing-owners').then((response) => setOwners(unwrap(response))).catch(() => undefined)
    }, 0)
    return () => window.clearTimeout(task)
  }, [])
  const loadSelected = useCallback(async (sessionId: number) => {
    try { setSelectedSession(unwrap(await api.get<ApiEnvelope<DiningSession>>(`/api/v1/dining-sessions/${sessionId}`))) } catch (requestError) { setError(errorMessage(requestError)) }
  }, [])
  const loadInvoice = useCallback(async (invoiceId: number) => { try { setInvoice(unwrap(await api.get<ApiEnvelope<Invoice>>(`/api/v1/invoices/${invoiceId}`))) } catch (requestError) { setError(errorMessage(requestError)) } }, [])
  useEffect(() => { const task = window.setTimeout(() => void loadTables(), 0); return () => window.clearTimeout(task) }, [loadTables])
  useEffect(() => {
    if (selectedBillingSessionId) return
    if (requestedSessionId) {
      const match = tables.find((table) => table.active_session?.id === requestedSessionId)?.active_session
      if (match) setSelectedSession(match)
      else void loadSelected(requestedSessionId)
      return
    }
    if (requestedTableId) {
      const match = tables.find((table) => table.id === requestedTableId)?.active_session
      if (match) setSelectedSession(match)
      return
    }
    const pending = tables.find((table) => table.display_status === 'pending_bill')?.active_session
    if (pending) setSelectedSession(pending)
  }, [tables, selectedBillingSessionId, requestedSessionId, requestedTableId, loadSelected])
  useEffect(() => {
    if (!selectedBillingSessionId) return
    const task = window.setTimeout(() => void loadSelected(selectedBillingSessionId), 0)
    return () => window.clearTimeout(task)
  }, [selectedBillingSessionId, loadSelected])
  useEffect(() => { const task = window.setTimeout(() => { if (selectedSession?.invoice?.id) void loadInvoice(selectedSession.invoice.id); else setInvoice(null) }, 0); return () => window.clearTimeout(task) }, [selectedSession?.id, selectedSession?.invoice?.id, loadInvoice])
  const outletId = activeOutletId ?? tables[0]?.outlet_id
  const { status } = useRestaurantRealtime({ outletId, onUpdate: (event) => {
    if (event.type === 'connection_restored') { void loadTables(); if (selectedBillingSessionId) void loadSelected(selectedBillingSessionId); return }
    if (event.type === 'live_item_done' || event.type === 'live_ticket_done') {
      void loadTables()
      if (selectedBillingSessionId && event.session_id === selectedBillingSessionId) void loadSelected(selectedBillingSessionId)
      return
    }
    setTables((current) => {
      const result = applyTableEvent(current, event)
      if (!result.handled) { void loadTables(); return current }
      return result.tables
    })
    if (event.type === 'table_closed' && event.session_id === selectedBillingSessionId) {
      setSelectedSession(null)
      setInvoice(null)
      return
    }
    if (selectedBillingSessionId && event.session_id === selectedBillingSessionId && (event.type === 'order_sent' || event.type === 'item_cancelled' || event.type === 'bill_requested' || event.type === 'table_shifted' || event.type === 'billing_totals_updated')) {
      void loadSelected(selectedBillingSessionId)
    }
    if (event.type === 'invoice_created' && event.session_id === selectedBillingSessionId && typeof event.data?.invoice_id === 'number') {
      void loadInvoice(event.data.invoice_id)
    }
    if (event.type === 'invoice_reopened' && selectedBillingSessionId && event.session_id === selectedBillingSessionId) {
      setInvoice(null)
      void loadSelected(selectedBillingSessionId)
    }
  } })
  const refreshBilling = useCallback(async () => {
    const requests: Array<Promise<void>> = [loadTables()]
    if (status !== 'live' && selectedBillingSessionId) requests.push(loadSelected(selectedBillingSessionId))
    await Promise.all(requests)
  }, [loadSelected, loadTables, selectedBillingSessionId, status])
  useOperationalRefresh(refreshBilling, status)
  const billed = Boolean(invoice ?? selectedSession?.invoice)
  const shortcutQueue = useBillingShortcuts({
    outletId: activeOutletId ?? selectedSession?.outlet_id,
    session: selectedSession,
    enabled: Boolean(selectedSession) && !billed && sessionCanTakeOrders(selectedSession) && can(session, 'orders.create'),
    blocked: busy,
    onSessionUpdated: (updated) => setSelectedSession((current) => current?.id === updated.id ? updated : current),
    onQueueDrained: loadTables,
    onNotice: setNotice,
    onError: setError,
  })
  const billingBusy = busy || shortcutQueue.hasPending
  const billBase = selectedSession ? value(selectedSession.subtotal) + value(selectedSession.tax_amount) + value(selectedSession.service_charge_amount) : 0
  useEffect(() => {
    if (billed) return
    setGuest({ customer_name: '', customer_phone: '', customer_email: '', customer_gstin: '' })
  }, [billed, selectedSession?.id])
  useEffect(() => {
    if (!selectedSession || billed) return
    const amount = value(selectedSession.discount_amount)
    const storedPercent = selectedSession.discount_percent
    const base = value(selectedSession.subtotal) + value(selectedSession.tax_amount) + value(selectedSession.service_charge_amount)
    setDiscount(amount ? amount.toFixed(2) : '')
    if (storedPercent != null && storedPercent !== '') setDiscountPercent(String(Number(storedPercent)))
    else setDiscountPercent(base > 0 && amount > 0 ? ((amount / base) * 100).toFixed(2) : '')
  }, [selectedSession?.id, selectedSession?.discount_amount, selectedSession?.discount_percent, selectedSession?.subtotal, selectedSession?.tax_amount, selectedSession?.service_charge_amount, billed])
  const guestPayload = () => ({
    ...Object.fromEntries(Object.entries(guest).map(([key, value]) => [key, value.trim() || null])),
    charged_to_user_id: chargedToUserId ? Number(chargedToUserId) : null,
  })
  const applyDiscount = async () => {
    if (!selectedSession || billingBusy || !can(session, 'billing.discount')) return
    setBusy(true)
    try {
      const payload = lastDiscountField.current === 'percent'
        ? { discount_percent: value(discountPercent) }
        : { discount_amount: value(discount) }
      const updated = unwrap(await api.post<ApiEnvelope<DiningSession>>(`/api/v1/dining-sessions/${selectedSession.id}/discount`, payload))
      setSelectedSession(updated)
      setNotice('Discount applied to the session.')
    } catch (requestError) { setError(errorMessage(requestError)) } finally { setBusy(false) }
  }
  const setMinimumBillApplied = async (applied: boolean) => {
    if (!selectedSession || billingBusy || !can(session, 'billing.discount')) return
    setBusy(true)
    setError('')
    try {
      const updated = unwrap(await api.patch<ApiEnvelope<DiningSession>>(`/api/v1/dining-sessions/${selectedSession.id}/minimum-bill`, { applied }))
      setSelectedSession(updated)
      await loadTables()
      setNotice(applied ? 'Minimum table bill applied.' : 'Minimum table bill waived for this table.')
    } catch (requestError) { setError(errorMessage(requestError)) } finally { setBusy(false) }
  }
  const createInvoice = async () => {
    if (!selectedSession || billingBusy) return
    const popup = openThermalReceiptWindow()
    setBusy(true)
    try {
      const created = unwrap(await api.post<ApiEnvelope<Invoice>>(`/api/v1/dining-sessions/${selectedSession.id}/invoice`, guestPayload()))
      setInvoice(created)
      if (popup) {
        printReceipt(created, false, popup)
      } else {
        setNotice(`Invoice ${created.invoice_number} created.`)
        setError('Printing was blocked by the browser. Allow pop-ups and try again.')
      }
    } catch (requestError) {
      popup?.close()
      setError(errorMessage(requestError))
    } finally { setBusy(false) }
  }
  const requestBill = async () => { if (!selectedSession || billingBusy) return; setBusy(true); try { const updated = unwrap(await api.post<ApiEnvelope<DiningSession>>(`/api/v1/dining-sessions/${selectedSession.id}/request-bill`)); setSelectedSession(updated); setNotice('Ready to apply discount and create the bill.') } catch (requestError) { setError(errorMessage(requestError)) } finally { setBusy(false) } }
  const cancelLine = async (group: BillLineGroup<OrderItem>, rawQty: string) => {
    if (billingBusy) return
    const qty = value(rawQty)
    const cancellable = group.items.filter((item) => canCancelItem(session, item))
    const units = takeExcludeUnits(cancellable, qty)
    if (qty <= 0 || units.reduce((sum, unit) => sum + unit.quantity, 0) < qty) {
      setError('You can only exclude a quantity you are allowed to cancel.')
      return
    }
    setBusy(true)
    try {
      for (const unit of units) {
        const whole = Math.abs(unit.quantity - Number(unit.item.quantity)) < 0.0005
        await api.post(`/api/v1/order-items/${unit.item.id}/cancel`, whole ? { reason: 'Excluded from bill' } : { reason: 'Excluded from bill', quantity: unit.quantity })
      }
      setExcludeTarget(null)
      if (selectedSession) await loadSelected(selectedSession.id)
      await loadTables()
      setNotice(`${qtyLabel(qty)} × ${group.item_name} removed from this bill.`)
    } catch (requestError) { setError(errorMessage(requestError)) } finally { setBusy(false) }
  }
  const addQuantity = async (group: BillLineGroup<OrderItem>, rawQty: string, closeDialog = false) => {
    if (!selectedSession || !group.product_id || billingBusy || !can(session, 'orders.create')) return
    const qty = value(rawQty)
    if (!Number.isFinite(qty) || qty <= 0 || qty > 9999) {
      setError('Enter a quantity greater than 0 and no more than 9999.')
      return
    }
    setError('')
    setBusy(true)
    try {
      const updated = unwrap(await api.post<ApiEnvelope<DiningSession>>(`/api/v1/dining-sessions/${selectedSession.id}/orders`, { items: [{ product_id: group.product_id, quantity: qty }] }, { headers: idempotencyHeaders() }))
      setSelectedSession(updated)
      await loadTables()
      if (closeDialog) setAddTarget(null)
      const tableCodes = [updated.dining_table?.code, ...(updated.joined_tables ?? []).map((table) => table.code)].filter((code): code is string => Boolean(code)).join('/')
      setNotice(`Added ${qtyLabel(qty)} × ${group.item_name}${tableCodes ? ` to ${tableCodes}` : ''}.`)
    } catch (requestError) { setError(errorMessage(requestError)) } finally { setBusy(false) }
  }
  const addUnit = async (group: BillLineGroup<OrderItem>) => addQuantity(group, '1')
  const completeKitchenItems = async (group: BillLineGroup<OrderItem>) => {
    if (!selectedSession || billingBusy || !can(session, 'billing.create')) return
    const items = unfinishedKitchenItems(group.items)
    if (!items.length) return
    const count = items.reduce((sum, item) => sum + Number(item.quantity), 0)
    setError('')
    setBusy(true)
    setAttentionGroupKey(group.key)
    try {
      const result = unwrap(await api.post<ApiEnvelope<{ session: DiningSession }>>(`/api/v1/dining-sessions/${selectedSession.id}/track-items-done`, { item_ids: items.map((item) => item.id) }, { headers: idempotencyHeaders() }))
      setSelectedSession(result.session)
      await loadTables()
      setNotice(`${qtyLabel(count)} × ${group.item_name} marked done for kitchen.`)
    } catch (requestError) {
      setError(errorMessage(requestError))
    } finally {
      setAttentionGroupKey(null)
      setBusy(false)
    }
  }
  const closeWithoutSale = async () => { if (!selectedSession || billingBusy || closeWithoutSaleReason.trim().length < 3) return; setBusy(true); setError(''); try { await api.post(`/api/v1/dining-sessions/${selectedSession.id}/close-without-sale`, { reason: closeWithoutSaleReason.trim() }); setCloseWithoutSaleOpen(false); setCloseWithoutSaleReason(''); setSelectedSession(null); setInvoice(null); await loadTables(); setNotice('Zero-value session closed without a sale. The reason was added to the audit log.') } catch (requestError) { setError(errorMessage(requestError)) } finally { setBusy(false) } }
  const printReceipt = (bill: Invoice, duplicate: boolean, popup?: Window) => {
    if (!session) { popup?.close(); return }
    const items = (bill.items?.length ? bill.items : selectedSession?.orders.flatMap((order) => order.items).filter((item) => item.status !== 'cancelled')) ?? []
    const input = {
      hotel: session.hotel,
      outlet: session.outlets.find((outlet) => outlet.id === activeOutletId) ?? session.outlets[0],
      cashier: 'cashier',
      tableName: sessionDisplayName(selectedSession, tables.find((table) => table.active_session?.id === selectedSession?.id && isPrimaryMergedTable(table))?.name ?? selectedSession?.dining_table?.name ?? bill.dining_session?.dining_table?.name ?? 'Table'),
      serviceLabel: isParcelTable(tables.find((table) => table.active_session?.id === selectedSession?.id) ?? (selectedSession?.dining_table as DiningTable | undefined)) ? 'Parcel' : 'Dine In',
      invoice: bill,
      items,
      duplicate,
    }
    const printed = popup ? (writeThermalReceipt(popup, input), true) : printThermalReceipt(input)
    if (!printed) setError('Printing was blocked by the browser. Allow pop-ups and try again.')
    else { setError(''); setNotice(duplicate ? 'Duplicate receipt sent to the printer.' : 'Bill sent to the printer.') }
  }
  const billingCorrection = Boolean(selectedSession?.correction_of_invoice_id && selectedSession.status === 'closed')
  const openForItems = Boolean(selectedSession) && sessionCanTakeOrders(selectedSession) && !billed
  const billItems = !selectedSession || billed ? [] : (selectedSession.orders ?? []).flatMap((order) => order.items).filter((item) => item.status !== 'cancelled')
  const customerItems = groupBillLines(billItems.filter(printsOnCustomerBill))
  const internalItems = groupBillLines(billItems.filter((item) => !printsOnCustomerBill(item)))
  const sectionTotal = (items: typeof customerItems) => items.reduce((sum, item) => sum + item.line_total, 0)
  const changeDiscountPercent = (raw: string) => {
    lastDiscountField.current = 'percent'
    setDiscountPercent(raw)
    const pct = Number(raw)
    if (raw === '' || Number.isNaN(pct) || billBase <= 0) {
      if (raw === '') setDiscount('')
      return
    }
    setDiscount(((billBase * pct) / 100).toFixed(2))
  }
  const changeDiscountAmount = (raw: string) => {
    lastDiscountField.current = 'amount'
    setDiscount(raw)
    const amount = Number(raw)
    if (raw === '' || Number.isNaN(amount) || billBase <= 0) {
      if (raw === '') setDiscountPercent('')
      return
    }
    setDiscountPercent(((amount / billBase) * 100).toFixed(2))
  }
  const selectedTable = tables.find((table) => table.active_session?.id === selectedSession?.id)
  const minimumBillGross = value(selectedSession?.minimum_bill_charge) + value(selectedSession?.minimum_bill_tax_amount)
  const billBeforeMinimum = Math.max(0, value(selectedSession?.total_amount) - minimumBillGross)
  const minimumBillTarget = value(selectedSession?.minimum_bill_amount_snapshot)
  const minimumBillGap = Math.max(0, minimumBillTarget - billBeforeMinimum)
  const minimumBillEligible = Boolean(selectedSession?.minimum_bill_enabled_snapshot && !isParcelTable(selectedTable ?? (selectedSession?.dining_table as DiningTable | undefined)))
  const billingTables = tables.filter((table) => table.active_session && isPrimaryMergedTable(table)).sort(compareTables)
  const billingTablesTotal = billingTables.reduce((total, table) => total + value(table.current_total), 0)
  const renderBillLine = (group: BillLineGroup<OrderItem>) => {
    const canExclude = openForItems && group.items.some((item) => canCancelItem(session, item))
    const canAdd = openForItems && Boolean(group.product_id) && can(session, 'orders.create')
    const attentionItems = isDirectBillOutlet(session?.outlets, selectedTable?.outlet_id) ? unfinishedKitchenItems(group.items) : []
    const attentionCount = attentionItems.reduce((sum, item) => sum + Number(item.quantity), 0)
    const attentionLabel = `${qtyLabel(attentionCount)} ${group.item_name} item${attentionCount === 1 ? '' : 's'} still waiting for kitchen completion`
    const canComplete = can(session, 'billing.create')
    return <div className="invoice-line bill-qty-line" key={group.key}>
      <span className="bill-item-name">{group.item_name}{group.statuses.length ? <small>{statusSummary(group)}</small> : null}</span>
      <span className="bill-attention-cell">
        {attentionCount > 0 && (canComplete ? <button type="button" className="kitchen-attention-action" title={`${attentionLabel}. Mark done`} aria-label={`${attentionLabel}. Mark done`} disabled={billingBusy} aria-busy={attentionGroupKey === group.key} onClick={() => void completeKitchenItems(group)}><CircleAlert size={18} /></button> : <span className="kitchen-attention-static" title={attentionLabel} aria-label={attentionLabel} role="img"><CircleAlert size={18} /></span>)}
      </span>
      <b className="bill-line-quantity">{qtyLabel(group.quantity)}</b>
      <span className="bill-line-price">{money(group.unit_price, session?.hotel.currency_code)}</span>
      <strong className="bill-line-amount">{money(group.line_total, session?.hotel.currency_code)}</strong>
      <span className="bill-line-actions">
        {canExclude && <button type="button" className="text-danger" title={`Exclude ${group.item_name}`} aria-label={`Exclude ${group.item_name}`} disabled={billingBusy} onClick={() => group.quantity > 1 ? setExcludeTarget({ group, quantity: '1' }) : void cancelLine(group, '1')}><X size={15} /></button>}
        {canAdd && <button type="button" className="text-add" title={`Add 1 ${group.item_name}`} aria-label={`Add 1 ${group.item_name}`} disabled={billingBusy} onClick={() => void addUnit(group)}><Plus size={15} /></button>}
        {canAdd && <button type="button" className="text-add-quantity" title={`Add multiple ${group.item_name}`} aria-label={`Add multiple ${group.item_name}`} disabled={billingBusy} onClick={() => setAddTarget({ group, quantity: '' })}><ListPlus size={16} /></button>}
      </span>
    </div>
  }
  return <section className="billing-page">
    <div className="page-heading"><div><p className="eyebrow">COUNTER BILLING</p><h1>Settle table bills</h1><p>Create the final bill, take split payments, and retain corrections safely.</p></div><div className="heading-actions"><Link className="button button-secondary" to="/app/billing/history"><History size={15} />Previous bills</Link><ConnectionState status={status} /></div></div>
    <div className="billing-layout enhanced-billing-layout"><aside className="billing-session-list"><h2>Open tables & parcels</h2>{billingTables.map((table) => { const label = mergedTableLabel(table); const openFor = elapsedHm(table.active_session?.opened_at, clock); const attentionCount = isDirectBillOutlet(session?.outlets, table.outlet_id) ? kitchenAttentionCount(table.active_session) : 0; const attentionLabel = `${qtyLabel(attentionCount)} kitchen item${attentionCount === 1 ? '' : 's'} still unfinished`; return <button type="button" className={`bill-table ${selectedSession?.id === table.active_session?.id ? 'active' : ''} ${table.display_status === 'pending_bill' ? 'needs-bill' : ''}`} key={table.active_session?.id ?? table.id} onClick={() => setSelectedSession(table.active_session ?? null)}><span><strong className="bill-table-title">{label.title}{attentionCount > 0 && <span className="bill-table-attention" role="img" aria-label={attentionLabel} title={attentionLabel}><CircleAlert size={16} /></span>}</strong><small>{isParcelTable(table) ? 'Parcel' : readable(table.display_status)} · {isParcelTable(table) ? 'takeaway' : `${table.active_session?.guest_count} guests`}{openFor ? ` · ${openFor}` : ''}{label.detail ? ` · ${label.detail}` : ''}</small></span><b>{money(table.current_total, session?.hotel.currency_code)}</b></button> })}<div className="billing-list-total" aria-label={`Total across ${billingTables.length} open tables and parcels`}><span>Total<small>{billingTables.length} open {billingTables.length === 1 ? 'bill' : 'bills'}</small></span><strong>{money(billingTablesTotal, session?.hotel.currency_code)}</strong></div></aside>
      <main className="invoice-panel receipt-panel">{!selectedSession ? <div className="invoice-empty"><CircleDollarSign size={38} /><h2>Select a table</h2><p>Pending-bill tables are highlighted so the counter can settle them quickly.</p></div> : invoice ? <InvoiceReceiptPanel invoice={invoice} busy={billingBusy} tableName={sessionDisplayName(selectedSession, selectedTable && isPrimaryMergedTable(selectedTable) ? selectedTable.name : selectedSession.dining_table?.name)} serviceLabel={isParcelTable(selectedTable ?? (selectedSession.dining_table as DiningTable | undefined)) ? 'Parcel' : 'Dine In'} onBusy={setBusy} onInvoiceChange={(updated) => { setInvoice(updated); if (updated.payment_status === 'paid' && selectedSession) setTables((openTables) => openTables.map((entry) => entry.active_session?.id === selectedSession.id ? { ...entry, display_status: 'available', current_total: '0.00', active_session: null } : entry)) }} onNotice={setNotice} onError={setError} onReopened={(updated) => { setInvoice(null); setSelectedSession(updated); void loadTables() }} onReleased={() => { setInvoice(null); setSelectedSession(null); void loadTables() }} onVoided={() => { setInvoice(null); setSelectedSession(null); void loadTables() }} /> : selectedSession.invoice ? <div className="invoice-empty"><h2>Loading bill…</h2></div> : <>
        <div className="invoice-heading"><div><h2>{selectedSession.display_name ?? selectedSession.dining_table?.name ?? 'Current table'}</h2><span>{shortcutQueue.hasPending ? `Adding ${shortcutQueue.pendingUnits} shortcut item${shortcutQueue.pendingUnits === 1 ? '' : 's'}…` : 'Bill not yet created'}</span></div></div>
        {can(session, 'orders.create') && shortcutQueue.shortcuts.length > 0 && <section className="billing-shortcut-strip" aria-label="Billing number shortcuts">
          <header><Keyboard size={17} /><span><strong>Number shortcuts</strong><small>Press a number key or tap an item to add one.</small></span>{shortcutQueue.hasPending && <b aria-live="polite">Adding {shortcutQueue.pendingUnits}…</b>}</header>
          <div>{shortcutQueue.shortcuts.map((shortcut) => <button key={shortcut.key} type="button" disabled={busy || shortcutQueue.failed || !shortcut.is_available || !openForItems} title={shortcut.is_available ? `Add 1 ${shortcut.product.name}` : shortcut.unavailable_reason ?? 'This shortcut is unavailable'} aria-label={`Key ${shortcut.key}: add 1 ${shortcut.product.name}`} onClick={() => shortcutQueue.enqueueShortcut(shortcut)}><kbd>{shortcut.key}</kbd><span><strong>{shortcut.product.name}</strong>{shortcut.product.serving_size && <small>{shortcut.product.serving_size}</small>}</span></button>)}</div>
        </section>}
        {shortcutQueue.failed && <div className="form-error form-notice"><span>A shortcut batch could not be confirmed. Retry it with the same idempotency key before continuing.</span><div className="row-actions"><button type="button" className="button button-secondary" onClick={shortcutQueue.retryFailed}>Retry</button><button type="button" className="button button-secondary" onClick={shortcutQueue.discardFailed}>Discard pending batch</button></div></div>}
        <div className="invoice-lines">
          <div className="bill-line-section">
            {internalItems.length > 0 && customerItems.length > 0 && <h3>Customer bill</h3>}
            {customerItems.length > 0 && <div className="bill-qty-head"><span>Item</span><span aria-hidden="true"></span><span>Qty</span><span>Price</span><span>Amt</span><span>Actions</span></div>}
            {customerItems.map(renderBillLine)}
            {customerItems.length > 0 && <div className="bill-line-subtotal"><span>Items total</span><strong>{money(sectionTotal(customerItems), session?.hotel.currency_code)}</strong></div>}
            {!customerItems.length && !internalItems.length && <p className="bill-empty-lines">No items on this bill yet.</p>}
          </div>
          {internalItems.length > 0 && <div className="bill-line-section internal-bill-section">
            <h3>Not on customer bill</h3>
            <div className="bill-qty-head"><span>Item</span><span aria-hidden="true"></span><span>Qty</span><span>Price</span><span>Amt</span><span>Actions</span></div>
            {internalItems.map(renderBillLine)}
            <div className="bill-line-subtotal"><span>Other total</span><strong>{money(sectionTotal(internalItems), session?.hotel.currency_code)}</strong></div>
          </div>}
          {minimumBillGross > 0 && <div className="bill-line-subtotal minimum-bill-line"><span>Minimum bill adjustment{value(selectedSession.minimum_bill_tax_amount) > 0 ? ` (includes ${money(selectedSession.minimum_bill_tax_amount, session?.hotel.currency_code)} tax)` : ''}</span><strong>{money(minimumBillGross, session?.hotel.currency_code)}</strong></div>}
        </div>
        {billingCorrection && <p className="billing-correction-note">Billing-only correction. The original table remains available; adjust existing lines here and create the corrected bill.</p>}
        {can(session, 'orders.create') && openForItems && <button type="button" className="button button-secondary" disabled={billingBusy} onClick={() => navigate(`/app/orders?table=${selectedSession.dining_table_id}&from=billing&session=${selectedSession.id}`)}><Plus size={15} />Include items</button>}
        {can(session, 'billing.discount') && <div className="discount-row discount-linked-row"><label className="field"><span>Discount %</span><input type="number" min="0" max="100" step="0.01" value={discountPercent} onChange={(event) => changeDiscountPercent(event.target.value)} placeholder="0" /></label><label className="field"><span>Discount amount</span><input type="number" min="0" step="0.01" value={discount} onChange={(event) => changeDiscountAmount(event.target.value)} placeholder="0.00" /></label><button type="button" className="button button-secondary" disabled={billingBusy} onClick={() => void applyDiscount()}>Apply</button></div>}
        {minimumBillEligible && <section className={`minimum-bill-control ${selectedSession.minimum_bill_applied ? 'is-applied' : 'is-waived'}`} aria-label="Minimum table bill">
          <div className="minimum-bill-control-copy"><strong>Minimum table bill</strong><span>Target {money(minimumBillTarget, session?.hotel.currency_code)} · Bill before minimum {money(billBeforeMinimum, session?.hotel.currency_code)}</span><small>{minimumBillGap <= 0 ? 'Target already reached. No extra charge is added.' : selectedSession.minimum_bill_applied ? `${money(minimumBillGap, session?.hotel.currency_code)} added to reach the target.` : `${money(minimumBillGap, session?.hotel.currency_code)} would be added if applied.`}</small></div>
          {can(session, 'billing.discount') ? <label className="minimum-bill-toggle"><input type="checkbox" checked={Boolean(selectedSession.minimum_bill_applied)} disabled={billingBusy} onChange={(event) => void setMinimumBillApplied(event.target.checked)} /><span>{selectedSession.minimum_bill_applied ? 'Applied' : 'Waived'}</span></label> : <span className="minimum-bill-status">{selectedSession.minimum_bill_applied ? 'Applied' : 'Waived'}</span>}
        </section>}
        {can(session, 'billing.create') && <div className="discount-row guest-details">{owners.length > 0 && <label className="field"><span>Put on owner</span><select value={chargedToUserId} onChange={(event) => { const next = event.target.value; setChargedToUserId(next); const owner = owners.find((entry) => String(entry.id) === next); if (owner) setGuest((currentGuest) => ({ ...currentGuest, customer_name: owner.name })) }}><option value="">Regular guest bill</option>{owners.map((owner) => <option key={owner.id} value={owner.id}>{owner.name}</option>)}</select></label>}<label className="field"><span>Guest / owner name</span><input value={guest.customer_name} onChange={(event) => setGuest((currentGuest) => ({ ...currentGuest, customer_name: event.target.value }))} placeholder="Not required to bill" /></label><label className="field"><span>Phone (optional)</span><input value={guest.customer_phone} onChange={(event) => setGuest((currentGuest) => ({ ...currentGuest, customer_phone: event.target.value }))} /></label><label className="field"><span>Email (optional)</span><input type="email" value={guest.customer_email} onChange={(event) => setGuest((currentGuest) => ({ ...currentGuest, customer_email: event.target.value }))} /></label><label className="field"><span>GSTIN (optional)</span><input value={guest.customer_gstin} onChange={(event) => setGuest((currentGuest) => ({ ...currentGuest, customer_gstin: event.target.value }))} /></label></div>}
        <div className="invoice-total"><span>Total</span><strong>{money(selectedSession.total_amount, session?.hotel.currency_code)}</strong>{value(selectedSession.discount_amount) > 0 ? <span>Discount {money(selectedSession.discount_amount, session?.hotel.currency_code)}</span> : null}</div>
        {selectedSession.status === 'occupied' && can(session, 'billing.request') && <button type="button" className="button button-secondary button-full" disabled={billingBusy} onClick={() => void requestBill()}><ReceiptText size={16} />Request bill</button>}
        {value(selectedSession.total_amount) === 0 ? can(session, 'billing.close_without_sale') ? <button type="button" className="button button-secondary button-full close-without-sale" disabled={billingBusy || (selectedSession.status !== 'pending_bill' && !billingCorrection)} onClick={() => setCloseWithoutSaleOpen(true)}><Undo2 size={16} />{selectedSession.status === 'pending_bill' || billingCorrection ? 'Close without sale' : 'Request bill first'}</button> : <p className="zero-sale-message">This zero-value session requires an authorized user to close it without a sale.</p> : <button type="button" className="button button-primary button-full" disabled={billingBusy || (selectedSession.status !== 'pending_bill' && !billingCorrection)} onClick={() => void createInvoice()}><ReceiptText size={16} />{shortcutQueue.hasPending ? 'Adding items…' : busy ? 'Creating…' : billingCorrection ? 'Create corrected bill' : 'Create final bill'}</button>}
      </>}</main></div>
    <Modal open={closeWithoutSaleOpen} title="Close without sale" onClose={() => !billingBusy && setCloseWithoutSaleOpen(false)}><p className="modal-intro">No invoice will be created. The table will become available and this reason will remain in the audit log.</p><label className="field"><span>Required reason</span><textarea rows={4} maxLength={1000} value={closeWithoutSaleReason} onChange={(event) => setCloseWithoutSaleReason(event.target.value)} placeholder="For example: all items cancelled before preparation" /></label><div className="form-action-row"><button type="button" className="button button-secondary" disabled={billingBusy} onClick={() => setCloseWithoutSaleOpen(false)}>Cancel</button><button type="button" className="button button-primary" disabled={billingBusy || closeWithoutSaleReason.trim().length < 3} onClick={() => void closeWithoutSale()}>{busy ? 'Closing…' : 'Close table'}</button></div></Modal>
    <Modal open={Boolean(excludeTarget)} title={`Exclude ${excludeTarget?.group.item_name ?? 'item'}?`} description="Cancelled quantity stays in history. The rest remains on the bill." onClose={() => !billingBusy && setExcludeTarget(null)}>{excludeTarget && <><p className="modal-intro">{qtyLabel(excludeTarget.group.quantity)} on this bill. Choose how many to exclude.</p><label className="field"><span>Quantity to exclude</span><input type="number" min={1} max={excludeTarget.group.quantity} step="1" value={excludeTarget.quantity} onChange={(event) => setExcludeTarget({ ...excludeTarget, quantity: event.target.value })} /></label><div className="form-action-row"><button type="button" className="button button-secondary" disabled={billingBusy} onClick={() => setExcludeTarget(null)}>Cancel</button><button type="button" className="button button-primary" disabled={billingBusy || value(excludeTarget.quantity) < 1 || value(excludeTarget.quantity) > excludeTarget.group.quantity} onClick={() => void cancelLine(excludeTarget.group, excludeTarget.quantity)}>{busy ? 'Saving…' : 'Exclude'}</button></div></>}</Modal>
    <Modal open={Boolean(addTarget)} title={`Add ${addTarget?.group.item_name ?? 'item'} quantity`} description="Add several of this item to the bill in one action." onClose={() => !billingBusy && setAddTarget(null)}>{addTarget && <><label className="field"><span>Quantity to add</span><input type="number" min="0.001" max="9999" step="any" inputMode="decimal" required value={addTarget.quantity} onChange={(event) => setAddTarget({ ...addTarget, quantity: event.target.value })} placeholder="For example: 6" /></label><div className="form-action-row"><button type="button" className="button button-secondary" disabled={billingBusy} onClick={() => setAddTarget(null)}>Cancel</button><button type="button" className="button button-primary" disabled={billingBusy || !Number.isFinite(value(addTarget.quantity)) || value(addTarget.quantity) <= 0 || value(addTarget.quantity) > 9999} onClick={() => void addQuantity(addTarget.group, addTarget.quantity, true)}>{busy ? 'Adding…' : 'Add quantity'}</button></div></>}</Modal>
    <Toast message={error || notice} tone={error ? 'error' : 'success'} onDismiss={() => { setNotice(''); setError('') }} />
  </section>
}
