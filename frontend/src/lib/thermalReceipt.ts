import type { Hotel, Invoice, Outlet } from '../types/api'

type ReceiptItem = {
  item_name: string
  quantity: string | number
  unit_price?: string | number
  line_total: string | number
  line_subtotal?: string | number
  tax_amount?: string | number
  print_on_bill?: boolean | null
  product?: { category?: { print_on_bill?: boolean | null } | null } | null
}

export function printsOnCustomerBill(item: { print_on_bill?: boolean | null; product?: { category?: { print_on_bill?: boolean | null } | null } | null }) {
  return item.print_on_bill !== false && item.product?.category?.print_on_bill !== false
}

export type ThermalReceiptInput = {
  hotel: Hotel
  outlet?: Pick<Outlet, 'name' | 'address'> | null
  cashier: string
  tableName: string
  serviceLabel?: string
  invoice: Invoice
  items: ReceiptItem[]
  duplicate: boolean
  mobileLayout?: boolean
}

const escapeHtml = (value: string) => value.replace(/[&<>'"]/g, (character) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;' })[character] ?? character)

const moneyPlain = (amount: string | number | undefined) => Number(amount ?? 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })

function qtyLabel(quantity: number) {
  return Number.isInteger(quantity) ? String(quantity) : quantity.toFixed(3).replace(/\.?0+$/, '')
}

export function aggregateReceiptItems(items: ReceiptItem[]) {
  const lines = new Map<string, { name: string; qty: number; price: number; amount: number }>()
  for (const item of items) {
    const qty = Number(item.quantity)
    const amount = Number(item.line_total)
    const price = Number(item.unit_price ?? (qty ? amount / qty : 0))
    const key = `${item.item_name}|${price}`
    const current = lines.get(key)
    if (current) {
      current.qty += qty
      current.amount += amount
    } else {
      lines.set(key, { name: item.item_name, qty, price, amount })
    }
  }
  return [...lines.values()]
}

export function openThermalReceiptWindow() {
  const popup = window.open('', '_blank', 'width=320,height=720')
  if (!popup) return null
  popup.opener = null
  return popup
}

function mobilePrintSource() {
  if (typeof window === 'undefined') return false
  return window.matchMedia('(max-width: 760px)').matches || Math.min(window.screen.width, window.screen.height) <= 760
}

export function writeThermalReceipt(popup: Window, input: ThermalReceiptInput) {
  popup.document.open()
  popup.document.write(thermalReceiptHtml({ ...input, mobileLayout: input.mobileLayout ?? mobilePrintSource() }))
  popup.document.close()
}

export function printThermalReceipt(input: ThermalReceiptInput) {
  const popup = openThermalReceiptWindow()
  if (!popup) return false
  writeThermalReceipt(popup, input)
  return true
}

export function thermalReceiptHtml(input: ThermalReceiptInput) {
  const { hotel, outlet, tableName, invoice, duplicate, mobileLayout = false, serviceLabel = 'Dine In' } = input
  const printable = input.items.filter(printsOnCustomerBill)
  const internal = input.items.filter((item) => !printsOnCustomerBill(item))
  const lines = aggregateReceiptItems(printable)
  const totalQty = lines.reduce((sum, line) => sum + line.qty, 0)
  const billed = invoice.billed_at ? new Date(invoice.billed_at) : new Date()
  const date = billed.toLocaleDateString('en-GB', { day: '2-digit', month: '2-digit', year: '2-digit', timeZone: hotel.timezone || 'Asia/Kolkata' })
  const time = billed.toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: hotel.timezone || 'Asia/Kolkata' })
  const city = (hotel.address ?? outlet?.address ?? '').split(',').map((part) => part.trim()).filter(Boolean).at(-1) ?? ''
  const place = outlet?.name && outlet.name !== hotel.name ? outlet.name : city
  const printedLinesTotal = printable.reduce((sum, item) => sum + Number(item.line_total), 0)
  const otherTotal = internal.reduce((sum, item) => sum + Number(item.line_total), 0)
  const minimumBillTotal = Number(invoice.minimum_bill_charge ?? 0) + Number(invoice.minimum_bill_tax_amount ?? 0)
  const invoiceDiscount = Number(invoice.discount_amount ?? 0)
  const grand = Number(invoice.total_amount)
  const itemRows = lines.map((line) => `<div class="line"><span>${escapeHtml(line.name)}</span><span>${qtyLabel(line.qty)}</span><span>${moneyPlain(line.price)}</span><span>${moneyPlain(line.amount)}</span></div>`).join('')

  return `<!doctype html><html><head><title>${escapeHtml(invoice.invoice_number)}</title>
<meta name="viewport" content="width=device-width, initial-scale=1" />
<style>
@page { size: 80mm auto; margin: 0; }
* { box-sizing: border-box; }
html, body {
  width: 80mm; max-width: 80mm; min-width: 80mm; margin: 0; padding: 0;
  background: #fff; color: #000;
  font-family: Arial, Helvetica, sans-serif;
  font-weight: 700;
  -webkit-text-size-adjust: 100%; text-size-adjust: 100%;
  -webkit-print-color-adjust: exact; print-color-adjust: exact;
}
@media print {
  @page { size: 80mm auto; margin: 0; }
  html, body { width: 80mm !important; max-width: 80mm !important; min-width: 80mm !important; margin: 0 !important; color: #000 !important; }
  .receipt { width: 80mm !important; }
}
.receipt { width: 80mm; padding: 2mm 3mm 0; font-size: 9pt; line-height: 1.28; font-weight: 700; }
.center { text-align: center; }
.hotel { margin: 1.5mm 0 1mm; font-size: 11.25pt; font-weight: 900; }
.muted { font-size: 8.25pt; font-weight: 700; }
.meta { display: flex; justify-content: space-between; gap: 1.5mm; margin: .75mm 0; font-weight: 700; }
.rule { margin: 2mm 0; border: 0; border-top: .4mm dashed #000; }
.head, .line { display: grid; grid-template-columns: minmax(0, 1.4fr) 7mm 13mm 15mm; gap: 1mm; font-weight: 700; }
.head { font-size: 8.25pt; font-weight: 900; }
.line { font-size: 9pt; }
.line span:first-child { overflow-wrap: anywhere; }
.line span:nth-child(n+2), .head span:nth-child(n+2) { text-align: right; }
.totals { display: flex; justify-content: space-between; gap: 2mm; font-size: 9pt; font-weight: 800; }
.grand { margin: 2.5mm 0 0; text-align: center; font-size: 12pt; font-weight: 900; }
.thanks { margin: 3mm 0 0; text-align: center; font-size: 10pt; font-weight: 900; }
.feed { margin: 0; padding: 5.5mm 0 2.5mm; text-align: center; font-size: 11pt; font-weight: 900; letter-spacing: .75mm; }
.mobile-print-source .receipt { padding: 2mm 2mm 0; font-size: 11pt; line-height: 1.34; }
.mobile-print-source .hotel { font-size: 14pt; }
.mobile-print-source .muted { font-size: 10pt; }
.mobile-print-source .head, .mobile-print-source .line { grid-template-columns: minmax(0, 1fr) 7mm 15mm 17mm; gap: .75mm; }
.mobile-print-source .head { font-size: 9.5pt; }
.mobile-print-source .line { font-size: 11pt; }
.mobile-print-source .totals { font-size: 11pt; }
.mobile-print-source .grand { font-size: 15pt; }
.mobile-print-source .thanks, .mobile-print-source .feed { font-size: 12pt; }
</style></head><body class="${mobileLayout ? 'mobile-print-source' : ''}">
<main class="receipt">
  ${duplicate ? '<p class="center muted">Duplicate</p>' : '<p class="center muted">Original</p>'}
  <p class="center hotel">${escapeHtml(hotel.legal_name || hotel.name)}</p>
  ${hotel.phone ? `<p class="center muted">${escapeHtml(hotel.phone)}</p>` : ''}
  ${place ? `<p class="center muted">${escapeHtml(place)}</p>` : ''}
  ${hotel.gstin ? `<p class="center muted">GSTIN: ${escapeHtml(hotel.gstin)}</p>` : ''}
  <p>Name: ${escapeHtml(invoice.customer_name?.trim() || '-')}</p>
  <div class="meta"><span>Date: ${date}</span><span>${escapeHtml(serviceLabel)}: ${escapeHtml(tableName)}</span></div>
  <div class="meta"><span>Time: ${time}</span></div>
  <div class="meta"><span>Cashier: cashier</span><span>Bill No: ${escapeHtml(invoice.invoice_number)}</span></div>
  <hr class="rule" />
  <div class="head"><span>Item</span><span>Qty</span><span>Price</span><span>Amount</span></div>
  ${itemRows}
  <hr class="rule" />
  <div class="totals"><span>Total Qty: ${qtyLabel(totalQty)}</span><span>Items total ${moneyPlain(printedLinesTotal)}</span></div>
  ${otherTotal > 0 ? `<div class="totals"><span></span><span>Other total ${moneyPlain(otherTotal)}</span></div>` : ''}
  ${minimumBillTotal > 0 ? `<div class="totals"><span></span><span>Minimum bill adjustment ${moneyPlain(minimumBillTotal)}</span></div>` : ''}
  ${invoiceDiscount > 0 ? `<div class="totals"><span></span><span>Discount ${moneyPlain(invoiceDiscount)}</span></div>` : ''}
  <p class="grand">Grand Total ₹ ${moneyPlain(grand)}</p>
  <p class="thanks">Thank You!!! Visit Again.</p>
  <p class="feed"><br><br><br><br>****</p>
</main>
<script>window.addEventListener('load', function () { window.focus(); window.print(); window.addEventListener('afterprint', function () { window.close() }) })</script>
</body></html>`
}
