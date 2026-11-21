import { Check, Keyboard, LoaderCircle, Search, X } from 'lucide-react'
import { useEffect, useMemo, useRef, useState } from 'react'
import { api, errorMessage } from '../../lib/api'
import type { ApiEnvelope, BillingShortcut, KitchenStation, Product } from '../../types/api'
import { money } from '../../pages/opsShared'

const SHORTCUT_KEYS = [1, 2, 3, 4, 5, 6, 7, 8, 9, 0] as const
type ShortcutKey = typeof SHORTCUT_KEYS[number]
type Draft = Record<ShortcutKey, number | null>
type OutletChoice = { id: number; name: string; is_active?: boolean }

function blankDraft(): Draft {
  return Object.fromEntries(SHORTCUT_KEYS.map((key) => [key, null])) as Draft
}

function draftFrom(bindings: BillingShortcut[]): Draft {
  const draft = blankDraft()
  bindings.forEach((binding) => { draft[binding.key as ShortcutKey] = binding.product_id })
  return draft
}

export function BillingShortcutSettings({
  products, stations, outlets, initialOutletId, currencyCode, onClose, onSaved,
}: {
  products: Product[]
  stations: KitchenStation[]
  outlets: OutletChoice[]
  initialOutletId: number | null
  currencyCode?: string
  onClose: () => void
  onSaved: (message: string) => void
}) {
  const usableOutlets = useMemo(() => outlets.filter((outlet) => outlet.is_active !== false || outlet.id === initialOutletId), [initialOutletId, outlets])
  const [outletId, setOutletId] = useState(() => usableOutlets.some((outlet) => outlet.id === initialOutletId) ? Number(initialOutletId) : (usableOutlets[0]?.id ?? 0))
  const [draft, setDraft] = useState<Draft>(blankDraft)
  const [selectedKey, setSelectedKey] = useState<ShortcutKey>(1)
  const [query, setQuery] = useState('')
  const [loading, setLoading] = useState(false)
  const [saving, setSaving] = useState(false)
  const [error, setError] = useState('')
  const requestSequence = useRef(0)

  useEffect(() => {
    if (!outletId) return
    const sequence = ++requestSequence.current
    const task = window.setTimeout(() => {
      setLoading(true)
      setError('')
      void api.get<ApiEnvelope<BillingShortcut[]>>(`/api/v1/outlets/${outletId}/product-shortcuts`)
        .then((response) => {
          if (requestSequence.current !== sequence) return
          setDraft(draftFrom(response.data.data))
          setSelectedKey((current) => SHORTCUT_KEYS.includes(current) ? current : 1)
        })
        .catch((requestError) => { if (requestSequence.current === sequence) setError(errorMessage(requestError)) })
        .finally(() => { if (requestSequence.current === sequence) setLoading(false) })
    }, 0)
    return () => window.clearTimeout(task)
  }, [outletId])

  const activeStations = useMemo(() => new Set(stations.filter((station) => station.is_active && station.outlet_id === outletId).map((station) => station.id)), [outletId, stations])
  const eligibleProducts = useMemo(() => products.filter((product) => product.is_active && (product.fulfillment_mode === 'direct' || (product.kitchen_station_id != null && activeStations.has(product.kitchen_station_id)))), [activeStations, products])
  const assignedElsewhere = useMemo(() => new Set(SHORTCUT_KEYS.filter((key) => key !== selectedKey).map((key) => draft[key]).filter((id): id is number => id !== null)), [draft, selectedKey])
  const normalizedQuery = query.trim().toLowerCase()
  const visibleProducts = useMemo(() => eligibleProducts
    .filter((product) => !assignedElsewhere.has(product.id))
    .filter((product) => !normalizedQuery || `${product.name} ${product.sku ?? ''} ${product.barcode ?? ''} ${product.serving_size ?? ''} ${product.category?.name ?? ''}`.toLowerCase().includes(normalizedQuery))
    .sort((a, b) => a.name.localeCompare(b.name))
    .slice(0, 60), [assignedElsewhere, eligibleProducts, normalizedQuery])
  const productsById = useMemo(() => new Map(products.map((product) => [product.id, product])), [products])
  const assignedCount = SHORTCUT_KEYS.filter((key) => draft[key] !== null).length

  async function save() {
    if (!outletId || loading || saving) return
    setSaving(true)
    setError('')
    try {
      const bindings = SHORTCUT_KEYS.flatMap((key) => draft[key] == null ? [] : [{ key, product_id: draft[key] }])
      const response = await api.put<ApiEnvelope<BillingShortcut[]>>(`/api/v1/outlets/${outletId}/product-shortcuts`, { bindings })
      setDraft(draftFrom(response.data.data))
      onSaved(`Saved ${response.data.data.length} billing shortcut${response.data.data.length === 1 ? '' : 's'} for ${usableOutlets.find((outlet) => outlet.id === outletId)?.name ?? 'this outlet'}.`)
    } catch (requestError) {
      setError(errorMessage(requestError))
    } finally {
      setSaving(false)
    }
  }

  return <section className="settings-card shortcut-settings" aria-labelledby="shortcut-settings-title">
    <div className="role-form-heading">
      <div><h2 id="shortcut-settings-title"><Keyboard size={19} />Billing number shortcuts</h2><p>Assign one product to each number key. The same assignments also appear as touch buttons in Billing.</p></div>
      <button type="button" className="button button-secondary" disabled={saving} onClick={onClose}>Close</button>
    </div>
    <div className="shortcut-settings-toolbar">
      <label className="field"><span>Outlet</span><select value={outletId} disabled={loading || saving} onChange={(event) => { setOutletId(Number(event.target.value)); setQuery('') }}>{usableOutlets.map((outlet) => <option key={outlet.id} value={outlet.id}>{outlet.name}</option>)}</select></label>
      <p><strong>{assignedCount} of 10 assigned</strong><span>Keys are saved separately for every outlet.</span></p>
    </div>
    {error && <p className="form-error form-notice" role="alert">{error}</p>}
    {loading ? <div className="shortcut-settings-loading"><LoaderCircle className="spin" size={22} />Loading saved shortcuts…</div> : <>
      <div className="shortcut-key-grid" role="list" aria-label="Number key assignments">
        {SHORTCUT_KEYS.map((key) => {
          const product = draft[key] ? productsById.get(Number(draft[key])) : null
          return <button key={key} type="button" role="listitem" className={`shortcut-key-card ${selectedKey === key ? 'selected' : ''} ${product ? 'assigned' : ''}`} aria-pressed={selectedKey === key} onClick={() => { setSelectedKey(key); setQuery('') }}>
            <kbd>{key}</kbd><span><strong>{product?.name ?? 'Choose product'}</strong><small>{product ? [product.serving_size, product.category?.name].filter(Boolean).join(' · ') || 'Assigned' : 'Not assigned'}</small></span>{selectedKey === key && <Check size={16} />}
          </button>
        })}
      </div>
      <div className="shortcut-product-picker">
        <header><div><h3>Product for key <kbd>{selectedKey}</kbd></h3><p>Only active products that can be ordered in this outlet are shown.</p></div>{draft[selectedKey] !== null && <button type="button" className="shortcut-remove" onClick={() => setDraft((current) => ({ ...current, [selectedKey]: null }))}><X size={15} />Remove</button>}</header>
        <label className="catalog-search"><Search size={17} /><input value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Search product, SKU or barcode" /></label>
        <div className="shortcut-product-list">
          {visibleProducts.map((product) => <button key={product.id} type="button" className={draft[selectedKey] === product.id ? 'selected' : ''} onClick={() => setDraft((current) => ({ ...current, [selectedKey]: product.id }))}>
            <span><strong>{product.name}</strong><small>{[product.serving_size, product.category?.name, product.fulfillment_mode === 'kitchen' ? 'Kitchen' : 'Direct service'].filter(Boolean).join(' · ')}</small></span><b>{money(product.selling_price, currencyCode)}</b>{draft[selectedKey] === product.id && <Check size={16} />}
          </button>)}
          {!visibleProducts.length && <p className="empty-row">No eligible products match this search.</p>}
        </div>
      </div>
    </>}
    <div className="shortcut-settings-actions"><button type="button" className="button button-secondary" disabled={loading || saving || assignedCount === 0} onClick={() => setDraft(blankDraft())}>Clear all</button><button type="button" className="button button-primary" disabled={!outletId || loading || saving} onClick={() => void save()}>{saving ? 'Saving…' : 'Save shortcuts'}</button></div>
  </section>
}
