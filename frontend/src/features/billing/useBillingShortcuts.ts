import { useCallback, useEffect, useRef, useState } from 'react'
import { api, errorMessage } from '../../lib/api'
import type { ApiEnvelope, BillingShortcut, DiningSession } from '../../types/api'
import { idempotencyHeaders, useRestaurantRealtime } from '../realtime/useRestaurantRealtime'

const IDLE_FLUSH_MS = 250
const MAX_BATCH_MS = 600
const MAX_BATCH_UNITS = 20

type BatchItem = { productId: number; name: string; quantity: number }
type ShortcutBatch = { idempotencyKey: string; sessionId: number; tableLabel: string; items: Map<number, BatchItem>; units: number }

type Options = {
  outletId?: number | null
  session: DiningSession | null
  enabled: boolean
  blocked: boolean
  onSessionUpdated: (session: DiningSession) => void
  onQueueDrained: () => void | Promise<void>
  onNotice: (message: string) => void
  onError: (message: string) => void
}

type QueueState = { pendingUnits: number; saving: boolean; failed: boolean }

const emptyQueueState: QueueState = { pendingUnits: 0, saving: false, failed: false }

function tableLabel(session: DiningSession) {
  const codes = [session.dining_table?.code, ...(session.joined_tables ?? []).map((table) => table.code)]
    .filter((code): code is string => Boolean(code))
  return codes.join('/') || session.display_name || session.dining_table?.name || 'selected table'
}

function addedMessage(batch: ShortcutBatch) {
  const items = [...batch.items.values()].map((item) => `${item.quantity} × ${item.name}`)
  return `Added ${items.join(', ')} to ${batch.tableLabel}.`
}

function keyTargetIsEditable(target: EventTarget | null) {
  return target instanceof HTMLElement && Boolean(target.closest('input, textarea, select, [contenteditable="true"], [role="dialog"]'))
}

export function useBillingShortcuts(options: Options) {
  const [shortcuts, setShortcuts] = useState<BillingShortcut[]>([])
  const [queueState, setQueueState] = useState<QueueState>(emptyQueueState)
  const shortcutsRef = useRef<BillingShortcut[]>([])
  const optionsRef = useRef(options)
  const bufferRef = useRef<ShortcutBatch | null>(null)
  const queueRef = useRef<ShortcutBatch[]>([])
  const activeRef = useRef<ShortcutBatch | null>(null)
  const failedRef = useRef<ShortcutBatch | null>(null)
  const processingRef = useRef(false)
  const idleTimerRef = useRef<number | null>(null)
  const maxTimerRef = useRef<number | null>(null)
  const mountedRef = useRef(true)

  useEffect(() => { optionsRef.current = options }, [options])
  useEffect(() => {
    mountedRef.current = true
    return () => { mountedRef.current = false }
  }, [])

  const syncQueueState = useCallback(() => {
    if (!mountedRef.current) return
    const batches = [bufferRef.current, activeRef.current, failedRef.current, ...queueRef.current]
    const pendingUnits = batches.reduce((sum, batch) => sum + (batch?.units ?? 0), 0)
    setQueueState({ pendingUnits, saving: processingRef.current, failed: failedRef.current !== null })
  }, [])

  const clearTimers = useCallback(() => {
    if (idleTimerRef.current !== null) window.clearTimeout(idleTimerRef.current)
    if (maxTimerRef.current !== null) window.clearTimeout(maxTimerRef.current)
    idleTimerRef.current = null
    maxTimerRef.current = null
  }, [])

  const processQueue = useCallback(async () => {
    if (processingRef.current || failedRef.current) return
    processingRef.current = true
    syncQueueState()
    while (queueRef.current.length && !failedRef.current) {
      const batch = queueRef.current.shift()!
      activeRef.current = batch
      syncQueueState()
      try {
        const response = await api.post<ApiEnvelope<DiningSession>>(`/api/v1/dining-sessions/${batch.sessionId}/orders`, {
          items: [...batch.items.values()].map((item) => ({ product_id: item.productId, quantity: item.quantity })),
        }, { headers: { 'Idempotency-Key': batch.idempotencyKey } })
        if (mountedRef.current) {
          optionsRef.current.onSessionUpdated(response.data.data)
          optionsRef.current.onNotice(addedMessage(batch))
        }
      } catch (requestError) {
        failedRef.current = batch
        if (mountedRef.current) optionsRef.current.onError(`${errorMessage(requestError)} The shortcut batch is paused and can be retried safely.`)
      } finally {
        activeRef.current = null
        syncQueueState()
      }
    }
    processingRef.current = false
    syncQueueState()
    if (mountedRef.current && !failedRef.current && !queueRef.current.length && !bufferRef.current) {
      await optionsRef.current.onQueueDrained()
    }
  }, [syncQueueState])

  const flush = useCallback(() => {
    clearTimers()
    const batch = bufferRef.current
    if (!batch) return
    bufferRef.current = null
    queueRef.current.push(batch)
    syncQueueState()
    void processQueue()
  }, [clearTimers, processQueue, syncQueueState])

  const enqueueShortcut = useCallback((shortcut: BillingShortcut) => {
    const current = optionsRef.current
    if (!current.enabled || current.blocked || !shortcut.is_available || !current.session || failedRef.current) return false
    if (bufferRef.current && bufferRef.current.sessionId !== current.session.id) flush()
    let batch = bufferRef.current
    if (!batch) {
      batch = {
        idempotencyKey: idempotencyHeaders()['Idempotency-Key'],
        sessionId: current.session.id,
        tableLabel: tableLabel(current.session),
        items: new Map(),
        units: 0,
      }
      bufferRef.current = batch
      maxTimerRef.current = window.setTimeout(flush, MAX_BATCH_MS)
    }
    const items = new Map(batch.items)
    const item = items.get(shortcut.product_id)
    items.set(shortcut.product_id, item
      ? { ...item, quantity: item.quantity + 1 }
      : { productId: shortcut.product_id, name: shortcut.product.name, quantity: 1 })
    batch = { ...batch, items, units: batch.units + 1 }
    bufferRef.current = batch
    if (idleTimerRef.current !== null) window.clearTimeout(idleTimerRef.current)
    idleTimerRef.current = window.setTimeout(flush, IDLE_FLUSH_MS)
    syncQueueState()
    if (batch.units >= MAX_BATCH_UNITS) flush()
    return true
  }, [flush, syncQueueState])

  const load = useCallback(async () => {
    if (!options.outletId) {
      shortcutsRef.current = []
      setShortcuts([])
      return
    }
    try {
      const response = await api.get<ApiEnvelope<BillingShortcut[]>>(`/api/v1/outlets/${options.outletId}/product-shortcuts`)
      shortcutsRef.current = response.data.data
      setShortcuts(response.data.data)
    } catch (requestError) {
      optionsRef.current.onError(errorMessage(requestError))
    }
  }, [options.outletId])

  useEffect(() => {
    const task = window.setTimeout(() => {
      shortcutsRef.current = []
      setShortcuts([])
      void load()
    }, 0)
    return () => window.clearTimeout(task)
  }, [load, options.outletId])

  useRestaurantRealtime({ outletId: options.outletId, onUpdate: (event) => {
    if (event.type === 'billing_shortcuts_updated' || event.type === 'connection_restored') void load()
  } })

  useEffect(() => {
    if (bufferRef.current && bufferRef.current.sessionId !== options.session?.id) flush()
  }, [options.session?.id, flush])

  useEffect(() => {
    const onKeyDown = (event: KeyboardEvent) => {
      const current = optionsRef.current
      if (!current.enabled || current.blocked || event.defaultPrevented || event.repeat || event.ctrlKey || event.altKey || event.metaKey || event.shiftKey) return
      if (keyTargetIsEditable(event.target) || document.querySelector('[role="dialog"][aria-modal="true"]')) return
      if (!/^[0-9]$/.test(event.key)) return
      const shortcut = shortcutsRef.current.find((binding) => binding.key === Number(event.key))
      if (shortcut && enqueueShortcut(shortcut)) event.preventDefault()
    }
    const onVisibility = () => { if (document.hidden) flush() }
    const onPageHide = () => flush()
    window.addEventListener('keydown', onKeyDown)
    document.addEventListener('visibilitychange', onVisibility)
    window.addEventListener('pagehide', onPageHide)
    return () => {
      window.removeEventListener('keydown', onKeyDown)
      document.removeEventListener('visibilitychange', onVisibility)
      window.removeEventListener('pagehide', onPageHide)
      flush()
    }
  }, [enqueueShortcut, flush])

  const retryFailed = useCallback(() => {
    const failed = failedRef.current
    if (!failed) return
    failedRef.current = null
    queueRef.current.unshift(failed)
    syncQueueState()
    void processQueue()
  }, [processQueue, syncQueueState])

  const discardFailed = useCallback(() => {
    failedRef.current = null
    syncQueueState()
    void processQueue()
  }, [processQueue, syncQueueState])

  return {
    shortcuts,
    pendingUnits: queueState.pendingUnits,
    saving: queueState.saving,
    failed: queueState.failed,
    hasPending: queueState.pendingUnits > 0 || queueState.saving,
    flush,
    reload: load,
    enqueueShortcut,
    retryFailed,
    discardFailed,
  }
}
