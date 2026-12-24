import { memo, useState } from 'react'
import { qtyLabel } from '../lib/billLines'

export type KitchenQuantity = { product_id: number | null; item_name: string; serving_size: string | null; unit: string | null; quantity: string }

export const KitchenQueueSummary = memo(function KitchenQueueSummary({ rows, updating, failed }: { rows: KitchenQuantity[] | null; updating: boolean; failed: boolean }) {
  const [expanded, setExpanded] = useState(false)
  return <section className="kitchen-summary" aria-label="Still to prepare" aria-busy={updating}>
    <header><h2>Still to prepare</h2><span role="status">{failed ? 'Totals unavailable — refresh to retry' : updating ? 'Updating…' : rows?.length ? `${rows.length} item types` : 'No items waiting'}</span></header>
    {!failed && rows && rows.length > 0 && <>
      <ul className={`kitchen-summary-list ${expanded ? 'is-expanded' : ''}`}>
        {rows.map(row => <li key={JSON.stringify([row.product_id, row.item_name, row.serving_size, row.unit])}><span><strong>{row.item_name}</strong>{(row.serving_size || row.unit) && <small>{[row.serving_size, row.unit].filter(Boolean).join(' · ')}</small>}</span><b>{qtyLabel(Number(row.quantity))}</b></li>)}
      </ul>
      {rows.length > 4 && <button className={`text-action kitchen-summary-toggle ${rows.length <= 8 ? 'mobile-only-toggle' : ''}`} type="button" aria-expanded={expanded} onClick={() => setExpanded(value => !value)}>{expanded ? 'Show less' : 'Show all'}</button>}
    </>}
  </section>
})
