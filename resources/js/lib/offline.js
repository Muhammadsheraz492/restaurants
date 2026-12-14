import Dexie from 'dexie';
import { api } from '@/lib/http';

/**
 * Offline cashier (req Phase 11).
 *
 * The till must keep selling when the network drops: the menu is cached locally
 * and orders taken while offline are queued in IndexedDB, then replayed in
 * order when the connection returns.
 *
 * NOT ALLOWED OFFLINE (req): day close and fiscal invoicing. Both need the
 * server to be authoritative — a blind close computed against a stale drawer,
 * or an invoice filed twice with the tax authority, are not recoverable
 * mistakes. `canRunOffline()` is the single gate for that rule.
 */
const db = new Dexie('restaurant_pos_offline');
const MENU_CACHE_VERSION = 2;

db.version(1).stores({
    // A single cached menu snapshot, keyed by tenant.
    menu: 'tenant_id',
    // Orders taken offline, replayed oldest-first. `status` is indexed so the
    // queue can be counted without loading every payload.
    queue: '++id, status, created_at',
});

/** Actions that must never happen without the server. */
const ONLINE_ONLY = ['day_close', 'fiscal_invoice', 'register_close', 'payroll_post'];

export function canRunOffline(action) {
    return !ONLINE_ONLY.includes(action);
}

async function payExisting(orderId, payments, headers) {
    try {
        await api.post(`/v1/orders/${orderId}/pay`, { payments }, { headers });
    } catch (e) {
        const order = await api.get(`/v1/orders/${orderId}`).then((r) => r.data.data).catch(() => null);
        if (order?.status === 'completed') return;
        throw e;
    }
}

export const Offline = {
    db,

    /** Is the browser reporting a connection? */
    isOnline: () => navigator.onLine,

    /* ---- Menu snapshot -------------------------------------------------- */

    /** Cache the menu so the grid still renders with no network. */
    async cacheMenu(tenantId, menu) {
        await db.menu.put({ tenant_id: tenantId, version: MENU_CACHE_VERSION, menu, cached_at: new Date().toISOString() });
    },

    async cachedMenu(tenantId) {
        const row = await db.menu.get(tenantId);
        return row?.version === MENU_CACHE_VERSION ? row.menu : null;
    },

    async menuCachedAt(tenantId) {
        const row = await db.menu.get(tenantId);
        return row?.cached_at ?? null;
    },

    /* ---- Order queue ---------------------------------------------------- */

    /**
     * Queue one complete sale taken offline. The payload is everything the
     * server needs to recreate it, because by replay time the till may have
     * moved on to other orders.
     */
    async queueOrder(payload) {
        return db.queue.add({
            status: 'pending',
            created_at: new Date().toISOString(),
            payload,
            error: null,
        });
    },

    async pendingCount() {
        return db.queue.where('status').equals('pending').count();
    },

    async list() {
        return db.queue.orderBy('created_at').toArray();
    },

    async clearSynced() {
        return db.queue.where('status').equals('synced').delete();
    },

    /**
     * Replay the queue oldest-first, stopping at the first failure so orders
     * are never applied out of sequence (order numbers and stock deduction both
     * depend on the original order).
     *
     * @returns {Promise<{synced:number, failed:number}>}
     */
    async sync() {
        if (!navigator.onLine) return { synced: 0, failed: 0 };

        const pending = await db.queue.where('status').equals('pending').sortBy('created_at');
        let synced = 0;

        for (const row of pending) {
            try {
                const headers = row.payload.idempotency_key
                    ? { 'Idempotency-Key': row.payload.idempotency_key }
                    : {};

                if (row.payload.order_id) {
                    await payExisting(row.payload.order_id, row.payload.payments, headers);
                } else {
                    const order = await api.post('/v1/orders', row.payload.order).then((r) => r.data.data);

                if (row.payload.items?.length) {
                    await api.put(`/v1/orders/${order.id}`, { items: row.payload.items });
                }

                if (row.payload.payments?.length) {
                    await api.post(`/v1/orders/${order.id}/pay`, { payments: row.payload.payments }, { headers });
                    }
                }

                await db.queue.update(row.id, { status: 'synced', error: null, synced_at: new Date().toISOString() });
                synced++;
            } catch (e) {
                await db.queue.update(row.id, {
                    status: 'failed',
                    error: e.response?.data?.message || e.message || 'Sync failed',
                });

                // Stop on the first failure: replaying later orders first would
                // scramble the sequence.
                return { synced, failed: 1 };
            }
        }

        return { synced, failed: 0 };
    },

    /** Retry rows that previously failed, by putting them back in the queue. */
    async retryFailed() {
        await db.queue.where('status').equals('failed').modify({ status: 'pending', error: null });
        return this.sync();
    },
};

/**
 * Watch the connection and drain the queue when it returns. Returns a teardown
 * function so a component can stop listening on unmount.
 */
export function watchConnection(onChange) {
    const handle = async () => {
        const online = navigator.onLine;
        let result = null;

        if (online) {
            result = await Offline.sync();
        }

        onChange?.({ online, pending: await Offline.pendingCount(), result });
    };

    window.addEventListener('online', handle);
    window.addEventListener('offline', handle);
    handle();

    return () => {
        window.removeEventListener('online', handle);
        window.removeEventListener('offline', handle);
    };
}
