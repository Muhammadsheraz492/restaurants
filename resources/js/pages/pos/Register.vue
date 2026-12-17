<script setup>
import {
    ref,
    computed,
    onMounted,
    onBeforeUnmount,
    watch,
    nextTick,
} from "vue";
import { useRoute, useRouter } from "vue-router";
import { OrderingApi } from "@/lib/ordering";
import { TablesApi } from "@/lib/tables";
import { RegisterApi } from "@/lib/register";
import { useMoney } from "@/composables/useMoney";
import { useAuthStore } from "@/stores/auth";
import ItemDialog from "./ItemDialog.vue";
import PaymentDialog from "./PaymentDialog.vue";
import ComboDialog from "./ComboDialog.vue";
import CustomerDialog from "./CustomerDialog.vue";
import { PricingApi } from "@/lib/pricing";
import { DeliveryApi } from "@/lib/customers";
import { Offline, watchConnection } from "@/lib/offline";
import { printKitchenTicket, printKitchenAndReceipt } from "@/lib/kodprint";
import { printReceipt } from "@/lib/print";
import SearchableSelect from "@/components/SearchableSelect.vue";
import NumberInput from "@/components/NumberInput.vue";
import OrdersDialog from "./OrdersDialog.vue";
import DeliveryDetailsDialog from "./DeliveryDetailsDialog.vue";
import PosDialog from "@/components/PosDialog.vue";
import ThemeToggle from "@/components/ThemeToggle.vue";
import BranchSelector from "@/components/BranchSelector.vue";
import { toast as notify } from "vue-sonner";
import {
    Trash2,
    CreditCard,
    Loader2,
    Wallet,
    ChefHat,
    ReceiptText,
    Layers,
    User,
    Wifi,
    WifiOff,
    Search,
    UtensilsCrossed,
    Home,
    RotateCcw,
    X,
    CheckCircle2,
    Check,
    CloudOff,
    Laptop,
    Pause,
    Bike,
    ShoppingCart,
    ShoppingBag,
    Minus,
    Plus,
    LayoutGrid,
    Armchair,
    MapPin,
    MapPinHouse,
    ChevronLeft,
    ChevronRight,
} from "lucide-vue-next";
import { autoHideRef } from '@/lib/autoHide';

const { format } = useMoney();
const auth = useAuthStore();

const loading = ref(true);
const menu = ref({ categories: [], uncategorized: [] });
const methods = ref([]);
const activeCat = ref("all");
const itemSearch = ref("");

/*
 * The category strip scrolls sideways with no visible bar. Arrow buttons and
 * a soft fade appear on whichever side still has pills hidden, a mouse wheel
 * scrolls it sideways, and the picked pill is brought into view.
 */
const catStrip = ref(null);
const catMore = ref({ left: false, right: false });
function measureCats() {
    const el = catStrip.value;
    if (!el) return;
    catMore.value = {
        left: el.scrollLeft > 2,
        right: el.scrollLeft + el.clientWidth < el.scrollWidth - 2,
    };
}
function scrollCats(direction) {
    const el = catStrip.value;
    if (!el) return;
    el.scrollBy({ left: direction * Math.max(160, el.clientWidth * 0.7), behavior: "smooth" });
}
function wheelCats(e) {
    const el = catStrip.value;
    // Only a vertical wheel is turned sideways; a touchpad's own sideways
    // swipe already scrolls the strip.
    if (!el || Math.abs(e.deltaY) <= Math.abs(e.deltaX) || el.scrollWidth <= el.clientWidth) return;
    e.preventDefault();
    el.scrollLeft += e.deltaY;
}
let catResize = null;
watch(catStrip, (el, _old, onCleanup) => {
    if (!el) return;
    catResize = new ResizeObserver(measureCats);
    catResize.observe(el);
    // The pills arrive with the menu, after the strip itself.
    const content = new MutationObserver(() => nextTick(measureCats));
    content.observe(el, { childList: true });
    measureCats();
    onCleanup(() => {
        catResize?.disconnect();
        content.disconnect();
    });
});
watch(activeCat, () => nextTick(() => {
    catStrip.value
        ?.querySelector('[data-active-cat="true"]')
        ?.scrollIntoView({ behavior: "smooth", block: "nearest", inline: "nearest" });
}));

const session = ref(null);
const hasSession = computed(() => session.value?.status === "open");
const canTakeOrders = computed(() => !session.value || hasSession.value);
const canOpenDrawer = computed(() => auth.can("pos.session.view"));
// The letterhead this till prints under. It comes down with the drawer, so a
// kitchen slip built here carries the same name over the door as the receipt
// the server renders — and survives resetOrder(), which leaves the session be.
const printHeader = computed(() => session.value?.print_header ?? null);
const drawerNotice = computed(() => {
    if (!session.value)
        return "No cash drawer is open for you. You can take orders and send them to the kitchen; someone with an open drawer takes the payment.";
    if (session.value.status === "pending")
        return "Your drawer is waiting for you to count the opening float.";
    if (session.value.status === "awaiting_close")
        return "You have handed this drawer in. A manager is verifying the cash.";
    return "No cash drawer is open. Open one before taking orders.";
});
const drawerAction = computed(() =>
    session.value?.status === "pending"
        ? "Count the float"
        : "Go to cash drawer",
);

const DEFAULT_ORDER_TYPE = "takeaway";
const orderType = ref(DEFAULT_ORDER_TYPE);
// The seated visit this order belongs to, when it was opened from the floor
// plan rather than rung up cold at the till.
const tableSession = ref(null);
const tableLabel = ref("");
const tables = ref([]);
const selectedTableId = ref("");
const orderTypeOptions = computed(() =>
    [
        { value: "takeaway", label: "Takeaway" },
        { value: "dine_in", label: "Dine-in", module: "tables" },
        { value: "delivery", label: "Delivery", module: "delivery" },
    ].filter((o) => auth.hasModule(o.module)),
);
const tableOptions = computed(() =>
    tables.value
        // One table, one open bill: a table already carrying an unpaid order
        // is not offered — that order is resumed from Unpaid or the floor plan
        // instead. A retired table, or the one THIS bill sits on, still has to
        // be listed, or resuming the bill would blank the dropdown out.
        .filter(
            (table) =>
                String(table.id) === String(selectedTableId.value) ||
                (table.is_active && !table.has_open_order),
        )
        .map((table) => ({
            value: table.id,
            label: `${table.number}${table.floor ? ` · ${table.floor}` : ""}`,
            hint: table.status && table.status !== "free" ? table.status : "",
        })),
);

const needsTable = computed(
    () =>
        orderType.value === "dine_in" &&
        !tableSession.value &&
        !selectedTableId.value,
);

function requireTable() {
    if (!needsTable.value) return true;
    showError("Pick a table for a dine-in order.");
    return false;
}

/**
 * A delivery cannot be finished without somewhere to deliver it to.
 *
 * The rider's slip, the delivery board and the run all read the address off
 * the order, so one closed without an address goes on the board as a blank
 * line and the rider is left ringing the till to ask where they are going.
 *
 * A name, a phone and a street line are asked for — NOT a customer. Most
 * deliveries are for someone who rang once, and making them a customer record
 * to capture an address fills the book with rows nobody reads again. A regular
 * who belongs on the books is still attached with the Customer button, and
 * their saved address wins over anything typed here.
 *
 * Declared here so the gate reads the same as requireTable(); the state it
 * touches is defined further down the file, which is fine — nothing calls this
 * during setup.
 */
function requireDeliveryDetails() {
    if (!isDelivery.value) return true;
    if (attachedAddress.value) return true;
    if (serverOrder.value?.delivery_address) return true;

    openDeliveryDetails();
    showError("A delivery needs an address before it can go out.");

    return false;
}
// Only a dine-in order sits at a table, and a bill opened from the floor plan
// is already pinned to one — neither can be re-pointed from here.
const tableLocked = computed(() => !!tableSession.value);
const tableDisabled = computed(
    () => orderType.value !== "dine_in" || tableLocked.value,
);
const tablePlaceholder = computed(() =>
    orderType.value === "dine_in" ? "Select table *" : "No table",
);

/** Put the dropdown back on the table an order or visit already names. */
function selectTableByLabel(label) {
    tableLabel.value = label || "";
    const match = tables.value.find(
        (t) => String(t.number) === String(label ?? ""),
    );
    selectedTableId.value = match ? match.id : "";
}

const cart = ref([]);
// Below lg the cart is a full-screen sheet behind a floating button; the
// menu grid gets the whole width.
const cartOpen = ref(false);

/*
 * The cart as the cashier reads it: the line they just tapped on top.
 *
 * Ordering is a DISPLAY concern only. The array itself keeps insertion order,
 * because that is the order the lines go to the server and onto the kitchen
 * ticket — reshuffling it on every tap would reorder the ticket too. Each row
 * carries a `touched` counter instead, bumped when it is added and when the
 * same product is rung up again, and the view sorts on that. Rows rebuilt from
 * the server have no counter and fall back to newest-index-first.
 *
 * The +/- buttons deliberately do NOT bump it: a row that jumped to the top
 * under the cashier's finger would have them pressing the wrong line next.
 */
let cartTouch = 0;
const cartView = computed(() =>
    cart.value
        .map((row, i) => ({ row, i }))
        .sort((a, b) => (b.row.touched ?? 0) - (a.row.touched ?? 0) || b.i - a.i),
);
const cartCount = computed(() => cart.value.reduce((n, l) => n + Number(l.quantity || 1), 0));
const MAX_LINE_QUANTITY = 999;
const serverOrder = ref(null);
const syncing = ref(false);
const confirming = ref(false);
const error = autoHideRef('');
const holding = ref(false);
function showToast(msg, ms = 2500) {
    notify.success(msg, { duration: ms });
}
function showError(msg, ms = 4500) {
    error.value = msg;
    notify.error(msg, { duration: ms });
}
/*
 * Where a fired round goes: paper KOT, the KDS board, or both.
 *
 * This was a dropdown on the top bar, remembered in this browser's
 * localStorage — so the answer depended on whichever till the cashier was
 * standing at, and a new device started on whatever the code defaulted to. It
 * is now one tenant setting (Settings > Point of sale), delivered on the
 * session payload because a cashier holds no settings permission.
 *
 * The board is the Kitchen display module: a plan without it prints, and only
 * prints, whatever the setting says.
 */
const hasKitchenBoard = computed(() => auth.hasModule("kitchen"));
const kitchenDispatch = computed(() => {
    const chosen = auth.tenant?.pos?.kitchen_dispatch || "both";

    return hasKitchenBoard.value ? chosen : "print";
});
const sendsToPrint = computed(() => kitchenDispatch.value !== "board");
const sendsToBoard = computed(() => hasKitchenBoard.value && kitchenDispatch.value !== "print");

// Whether the receipt is printed when a bill is paid — the Print switch on
// the payment dialog, remembered on this device. KOTs are unaffected.
const PRINT_RECEIPT_KEY = "pos.print_receipt";
const printReceiptOn = ref(localStorage.getItem(PRINT_RECEIPT_KEY) !== "0");
watch(printReceiptOn, (v) => localStorage.setItem(PRINT_RECEIPT_KEY, v ? "1" : "0"));
const firedLines = computed(() =>
    (serverOrder.value?.items || []).filter((i) => i.fired_at && !i.is_voided),
);
const hasFired = computed(() => firedLines.value.length > 0);
const isConfirmed = computed(() => !!serverOrder.value?.confirmed_at);

function scheduleAutoFire() {}

const offline = ref({ online: true, pending: 0, notice: "" });
let stopWatching = null;
onBeforeUnmount(() => stopWatching?.());

const itemDialog = ref({ open: false, item: null });
const payDialog = ref({ open: false, busy: false, error: "" });
// The discount field under the subtotal: Rs or %, and the figure typed.
// Applied as it is typed — no reason prompt and no Apply button. Who may give
// a discount at all is the pos.register.discount permission.
const inlineDiscount = ref({ type: "amount", value: "" });
const canDiscount = computed(() => auth.can("pos.register.discount"));
const canTakePayment = computed(() => auth.can("pos.payment.take"));
const comboDialog = ref({ open: false, busy: false, error: "", initial: null });
const customerDialog = ref({ open: false });
// Free-text delivery details for a caller who is not a customer.
const deliveryDetails = ref({ open: false, busy: false, error: "" });

const route = useRoute();
const router = useRouter();

// Customer state
const attachedCustomer = ref(null);
const attachedAddress = ref(null);
const attachedBalance = computed(() => {
    const c = attachedCustomer.value;
    const b = Number(c?.current_balance) || 0;
    if (b > 0)
        return {
            text: `Owes ${format(b)}`,
            cls: "text-destructive bg-destructive/10",
        };
    if (b < 0)
        return {
            text: `${format(-b)} credit`,
            cls: "text-emerald-600 bg-emerald-600/10",
        };
    return { text: "No balance", cls: "text-muted-foreground bg-muted" };
});
const attachedCredit = computed(() => {
    const c = attachedCustomer.value;
    if (!c) return "";
    if (c.credit_limit === null) return "Unlimited credit";
    if (Number(c.credit_limit) === 0) return "No limit set";
    return `Limit ${format(c.credit_limit)}`;
});

// Combos state
const combos = ref([]);
const combosLoading = ref(false);
const comboError = autoHideRef('');

// Bills state
// Open orders, polled for the badge on the Orders button and handed to the
// dialog behind it. The dialog does its own searching and filtering.
const bills = ref({ open: false, rows: [], loading: false });
const ORDER_TYPE_LABELS = {
    dine_in: "Dine-in",
    takeaway: "Takeaway",
    delivery: "Delivery",
    self_order: "Self-order",
    aggregator: "Aggregator",
};

onMounted(async () => {
    const tenantId = auth.tenant?.id ?? auth.user?.tenant_id ?? 0;

    stopWatching = watchConnection(async ({ online, pending, result }) => {
        offline.value.online = online;
        offline.value.pending = pending;
        if (result?.synced)
            offline.value.notice = `${result.synced} offline sale(s) synced.`;
        else if (!online)
            offline.value.notice =
                "Offline — sales are being queued on this device.";
    });
    const livePrices = OrderingApi.menuPrices(orderType.value).catch(() => null);
    const tablesLoaded = refreshTables();

    try {
        const [m, pm, cur] = await Promise.all([
            OrderingApi.menu(),
            OrderingApi.paymentMethods(),
            RegisterApi.current(),
        ]);
        menu.value = m;
        methods.value = pm.filter((x) => x.is_active);
        session.value = cur;
        Offline.cacheMenu(tenantId, m).catch(() => {});
    } catch (e) {
        const cached = await Offline.cachedMenu(tenantId);
        if (cached) {
            menu.value = cached;
            offline.value.notice = "Offline — showing the last saved menu.";
        } else {
            showError("Could not load the menu, and there is no offline copy.");
        }
    }

    const live = await livePrices;
    if (live) applyLivePrices(live);
    livePricesTimer = setInterval(refreshLivePrices, 60000);

    await tablesLoaded;

    try {
        if (route.query.resume) {
            await resumeOrder(route.query.resume);
            router.replace({ name: "pos.register" });
        } else if (!route.query.table_session) {
            // Nothing was asked for by name: come back to the draft this
            // till was last on, so a reload picks the order up rather than
            // stranding it under Unpaid and starting a fresh one.
            await restoreLocalDraft();
        }
        if (route.query.table_session) {
            await attachTableSession(route.query.table_session);
            router.replace({ name: "pos.register" });
        }
    } finally {
        loading.value = false;
    }
    loadOpenBills();
});

const allItems = computed(() => [
    ...menu.value.categories.flatMap((c) => c.items),
    ...(menu.value.uncategorized || []),
]);
/**
 * The line name, by the same rule as OrderService::variantLabel: the size is
 * only bracketed when the product has more than one to choose from and the
 * size actually says something ("Regular" or the product's own name do not).
 */
function variantLabel(it, v) {
    const size = String(v.name ?? '').trim();
    const saysNothing = !size
        || size.toLowerCase() === 'regular'
        || size.toLowerCase() === String(it.name ?? '').trim().toLowerCase();

    return (it.variants?.length ?? 0) <= 1 || saysNothing ? it.name : `${it.name} (${size})`;
}

const variantIndex = computed(() =>
    allItems.value.flatMap((it) =>
        it.variants.map((v) => ({
            id: v.id,
            label: variantLabel(it, v),
            price: v.price,
            // A line is taxed by its item's tax — see OrderService::taxFor.
            tax_id: it.tax_id ?? null,
        })),
    ),
);

/*
 * Today's prices. The menu is cached with LIST prices, but a live price rule
 * ("10% off drinks", a happy hour) changes what the bill charges, and it
 * turns on and off with the clock and the order type. So the till asks the
 * server what each variant sells for right now and prices the grid, the
 * item dialog and the cart with that, keeping the list price beside it.
 * Refreshed on load, when the order type changes and once a minute.
 */
let livePricesTimer = null;
async function refreshLivePrices() {
    let live;
    try {
        live = await OrderingApi.menuPrices(orderType.value);
    } catch (_) {
        return; // offline: keep the prices already on screen
    }
    applyLivePrices(live);
}

function applyLivePrices(live) {
    for (const item of allItems.value) {
        for (const v of item.variants) {
            v.list_price ??= v.price;
            v.price = live?.[v.id] ?? v.list_price;
        }
    }
    // Lines already in the cart follow; deal shares and overrides are
    // priced by the server and stay as they are.
    cart.value = cart.value.map((row) =>
        row.localCombo || row.payload?.unit_price_override != null
            ? row
            : { ...row, ...buildDisplay(row.payload) },
    );
}
watch(orderType, refreshLivePrices);
onBeforeUnmount(() => clearInterval(livePricesTimer));

// The float was just counted (the gate over this page): reload the drawer so
// the till unlocks at once instead of staying greyed out until a reload.
async function onDrawerVerified() {
    try {
        session.value = await RegisterApi.current();
    } catch (_) {
        // leave the screen as it is; the next action re-checks with the server
    }
}
window.addEventListener("drawer-verified", onDrawerVerified);
onBeforeUnmount(() => window.removeEventListener("drawer-verified", onDrawerVerified));

let billsTimer = null;
watch(
    () => bills.value.open,
    (open) => {
        clearInterval(billsTimer);
        if (open) billsTimer = setInterval(loadOpenBills, 10000);
    },
);
onBeforeUnmount(() => clearInterval(billsTimer));
const variantById = computed(() =>
    Object.fromEntries(variantIndex.value.map((v) => [v.id, v])),
);
const modifierById = computed(() => {
    const map = {};
    for (const it of allItems.value) {
        for (const g of it.modifier_groups) {
            for (const m of g.modifiers) map[m.id] = m;
        }
    }
    return map;
});

const showingCombos = computed(() => activeCat.value === "combos");
/*
 * The search box, and "/" to reach it from anywhere on the till — the fastest
 * way to an item on a long menu should not need a mouse. Ignored while typing
 * into another field, so a "/" in a note or an address is still just a "/".
 */
const searchInput = ref(null);

/*
 * The category pills, "All" first, each with its item count so the row says
 * where things are before anything is tapped.
 */
const categoryPills = computed(() => [
    { value: "all", label: "All", count: allItems.value.length },
    ...menu.value.categories.map((c) => ({ value: c.id, label: c.name, count: c.items.length })),
]);

function focusSearchOnSlash(e) {
    if (e.key !== "/" || e.ctrlKey || e.metaKey || e.altKey) return;
    const el = e.target;
    const tag = (el?.tagName || "").toLowerCase();
    if (tag === "input" || tag === "textarea" || tag === "select" || el?.isContentEditable) return;
    e.preventDefault();
    searchInput.value?.focus();
}
onMounted(() => window.addEventListener("keydown", focusSearchOnSlash));
onBeforeUnmount(() => window.removeEventListener("keydown", focusSearchOnSlash));

const visibleItems = computed(() => {
    if (showingCombos.value) return [];
    const q = itemSearch.value.trim().toLowerCase();
    const filter = (items) =>
        !q
            ? items
            : items.filter((item) => item.name.toLowerCase().includes(q));
    if (activeCat.value === "all") return filter(allItems.value);
    const cat = menu.value.categories.find(
        (c) => String(c.id) === String(activeCat.value),
    );
    return cat ? filter(cat.items) : [];
});

// Deals match the search too: typing a name finds the deal on any tab, not
// just under "Deals & Combos".
const visibleCombos = computed(() => {
    if (showingCombos.value) return [];
    const q = itemSearch.value.trim().toLowerCase();
    if (!q) return [];
    return combos.value.filter((c) => (c.name || "").toLowerCase().includes(q));
});

/*
 * The deals the grid draws: every deal on the Deals tab — narrowed by the
 * search too, which the tab used to ignore — or, on any other tab, only the
 * ones a search turned up.
 */
const gridCombos = computed(() => {
    if (!showingCombos.value) return visibleCombos.value;
    const q = itemSearch.value.trim().toLowerCase();

    return q ? combos.value.filter((c) => (c.name || "").toLowerCase().includes(q)) : combos.value;
});

function onItemClick(item) {
    if (!canTakeOrders.value) return;
    const simple =
        item.variants.length === 1 &&
        !item.modifier_groups.length &&
        !item.allows_half_and_half;
    if (simple) {
        addLine({
            variant_id: item.variants[0].id,
            quantity: 1,
            modifiers: [],
        });
    } else {
        itemDialog.value = { open: true, item };
    }
}

function buildDisplay(line) {
    let name = "Item",
        unit = 0;
    if (line.halves) {
        const parts = line.halves.map((h) => variantById.value[h.variant_id]);
        unit = line.halves.reduce(
            (s, h) =>
                s +
                Math.round(
                    (variantById.value[h.variant_id]?.price || 0) *
                        h.multiplier,
                ),
            0,
        );
        name = parts.map((p) => `½ ${p?.label ?? ""}`).join(" / ");
    } else {
        const v = variantById.value[line.variant_id];
        unit = line.unit_price_override ?? (v?.price || 0);
        name = v?.label ?? "Item";
    }
    const mods = [];
    let est_addons = 0;
    for (const entry of line.modifiers || []) {
        const id = typeof entry === "object" ? entry.modifier_id : entry;
        const qty =
            typeof entry === "object" ? Math.max(1, entry.quantity || 1) : 1;
        const mod = modifierById.value[id];
        if (!mod) continue;
        est_addons += (mod.price_delta || 0) * qty;
        mods.push({
            name: mod.name,
            quantity: qty,
            price: mod.price_delta || 0,
        });
    }
    return { name, est_unit: unit, est_addons, modifiers: mods };
}
function mergeKeyFor(line) {
    if (line.combo_id || line.combo_line_key) return null;
    if ((line.modifiers || []).length) return null;
    if ((line.notes || "").trim()) return null;
    if (line.unit_price_override != null) return null;

    const halves = (line.halves || [])
        .map((h) => `${h.variant_id}:${h.multiplier}`)
        .sort()
        .join("|");

    return `${line.variant_id ?? ""}~${halves}`;
}

async function addLine(line) {
    const quantity = Math.min(
        MAX_LINE_QUANTITY,
        Math.max(1, Number(line.quantity) || 1),
    );
    const payload = { ...line, quantity };
    // Ringing the same product up again bumps the line it is already on,
    // rather than stacking a second identical row.
    const key = mergeKeyFor(line);
    const existing = key
        ? cart.value.find(
              (r) => !r.localCombo && mergeKeyFor(r.payload) === key,
          )
        : null;

    if (existing) {
        existing.quantity = Math.min(
            MAX_LINE_QUANTITY,
            existing.quantity + quantity,
        );
        existing.payload.quantity = existing.quantity;
        // Rung up again: bring it back to the top, where the cashier looks.
        existing.touched = ++cartTouch;
        queueDraftSave();
        return;
    }

    const { name, est_unit, est_addons, modifiers } = buildDisplay(payload);
    cart.value.push({
        name,
        est_unit,
        est_addons,
        modifiers,
        quantity,
        payload,
        touched: ++cartTouch,
    });
    queueDraftSave();
}
async function removeLine(i) {
    const row = cart.value[i];
    if (row.payload?.combo_id) {
        const key = row.payload.combo_line_key;
        cart.value = cart.value.filter(
            (r) => r.payload?.combo_line_key !== key,
        );
    } else {
        cart.value.splice(i, 1);
    }
    queueDraftSave();
}
function setQty(i, value) {
    const row = cart.value[i];
    const quantity = Number(value);
    row.quantity = Number.isFinite(quantity)
        ? Math.min(MAX_LINE_QUANTITY, Math.max(1, Math.floor(quantity)))
        : 1;
    row.payload.quantity = row.quantity;
    queueDraftSave();
}
function handleQuantityInput(i, event) {
    const row = cart.value[i];
    const input = event.target;
    const parsed = Number.parseInt(input.value, 10);
    const quantity = Number.isNaN(parsed)
        ? 1
        : Math.min(MAX_LINE_QUANTITY, Math.max(1, parsed));

    input.value = String(quantity);
    if (quantity !== row.quantity) setQty(i, quantity);
}
// A deal still waiting to be sent: change how many of it by pricing it again
// at the new quantity. The new lines are fetched BEFORE anything is touched and
// then swapped in where the old ones sat, so the row never disappears.
let comboQtyBusy = false;
async function setComboQty(i, value) {
    const deal = cart.value[i]?.localCombo;
    if (!deal || comboQtyBusy) return;
    const current = deal.quantity ?? 1;
    const parsed = Number(value);
    const quantity = Number.isFinite(parsed) ? Math.min(99, Math.max(1, Math.floor(parsed))) : current;
    if (quantity === current) return;
    const { key, ...payload } = deal;
    comboQtyBusy = true;
    try {
        const first = cart.value.findIndex((r) => r.localCombo?.key === key);
        const stamp = cart.value[first]?.touched ?? null;
        const rows = await buildLocalComboRows({ ...payload, quantity }, stamp);
        const at = cart.value.findIndex((r) => r.localCombo?.key === key);
        const rest = cart.value.filter((r) => r.localCombo?.key !== key);
        rest.splice(at < 0 ? rest.length : at, 0, ...rows);
        cart.value = rest;
        queueDraftSave();
    } catch (e) {
        notify.error(e.response?.data?.message || "Could not change that combo.");
    } finally {
        comboQtyBusy = false;
    }
}
const changeComboQty = (i, delta) => setComboQty(i, (cart.value[i]?.localCombo?.quantity ?? 1) + delta);
function handleComboQuantityInput(i, event) {
    const raw = event?.target ? event.target.value : event;
    setComboQty(i, raw);
}
const isFirstDealRow = (i) => {
    const key = cart.value[i]?.localCombo?.key;
    return !!key && cart.value.findIndex((r) => r.localCombo?.key === key) === i;
};
async function changeQty(i, delta) {
    const row = cart.value[i];
    setQty(i, row.quantity + delta);
}
async function chooseTable(id) {
    selectedTableId.value = id ?? "";
    const table = tables.value.find((row) => String(row.id) === String(id));
    tableLabel.value = table?.number || "";
    queueDraftSave();
}
/*
 * Order type as one tap rather than a dropdown.
 *
 * It is set on nearly every order and there are only three or four answers,
 * so a select cost two clicks — open, then pick — for something that fits on
 * the bar as buttons. Locked the same way the select was: a bill pinned to a
 * table, or one already out with a rider, cannot change what it is.
 */
const ORDER_TYPE_ICONS = {
    dine_in: UtensilsCrossed,
    takeaway: ShoppingBag,
    delivery: Bike,
};
function pickOrderType(value) {
    if (orderType.value === value) return;
    if (tableLocked.value || outWithRider.value) return;

    orderType.value = value;
    onMetaChange();
}

async function onMetaChange() {
    // A takeaway or a delivery has no table, so switching away from dine-in
    // drops the one that was picked instead of shipping a stale label to the
    // kitchen ticket.
    if (
        orderType.value !== "dine_in" &&
        (selectedTableId.value || tableLabel.value)
    ) {
        selectedTableId.value = "";
        tableLabel.value = "";
    }
    queueDraftSave();
}
async function clearCart() {
    // Nothing at all to clear.
    if (!cart.value.length && !serverOrder.value) return;

    if (cart.value.length) {
        cart.value = [];
        // A committed order is written through straight away so it never keeps
        // lines the cashier has just dropped; an uncommitted cart only has to
        // let go of what this device was holding.
        if (serverOrder.value) await flushDraft().catch(() => {});
        else {
            clearLocalDraft();
            draftState.value = "idle";
        }
        return;
    }
    resetOrder();
    showToast("New order started — the sent one is under Unpaid.");
}

async function holdOrder() {
    if ((!cart.value.length && !serverOrder.value) || holding.value) return;
    if (!requireTable()) return;
    holding.value = true;
    error.value = "";
    try {
        await flushDraft({ force: true, toast: false });
        const number = serverOrder.value?.order_number;
        resetOrder();
        showToast(
            number
                ? `Order #${number} held — resume it from Unpaid.`
                : "Order held.",
        );
    } catch (e) {
        showError(e.response?.data?.message || "Could not hold the order.");
    } finally {
        holding.value = false;
    }
}

function customerAttachment() {
    if (!attachedCustomer.value) return {};

    return {
        customer_id: attachedCustomer.value.id,
        customer_name: attachedCustomer.value.name,
        customer_phone: attachedCustomer.value.phone,
        // Only sent when there IS one. It used to go over as an explicit null
        // whenever no address was picked — including every autosave after
        // resuming an order, which does not restore it — and on a delivery
        // already on the road an explicit null reads as "send this somewhere
        // else", which the API refuses:
        //   "Order 1007 is on the road — only its zone and rider can change."
        // That is what stopped an out-for-delivery bill being charged at all.
        ...(attachedAddress.value?.id
            ? { customer_address_id: attachedAddress.value.id }
            : {}),
    };
}

const AUTOSAVE_DELAY = 600;
const draftState = ref("idle");
let autosaveTimer = null;
let syncChain = Promise.resolve();

const draftBadge = computed(() => {
    switch (draftState.value) {
        case "saving":
            return { text: "Saving", cls: "text-muted-foreground" };
        case "local":
            return { text: "Draft", cls: "text-muted-foreground" };
        case "pending":
            return { text: "Unsaved", cls: "text-amber-600" };
        case "error":
            return { text: "Not saved", cls: "text-destructive" };
        case "saved":
            return { text: "Saved", cls: "text-emerald-600" };
        default:
            return null;
    }
});

function queueDraftSave() {
    persistLocalDraft();

    // Not committed yet: the cart stays on this device, so no order number is
    // burned and nothing appears under Unpaid until the cashier says so.
    if (!serverOrder.value) {
        draftState.value = cart.value.length ? "local" : "idle";
        return;
    }

    // Already a real order — keep the server copy in step, debounced.
    draftState.value = "pending";
    clearTimeout(autosaveTimer);
    autosaveTimer = setTimeout(() => {
        autosaveTimer = null;
        sync({ silent: true }).catch(() => {});
    }, AUTOSAVE_DELAY);
}

function flushDraft(opts = {}) {
    clearTimeout(autosaveTimer);
    autosaveTimer = null;
    return sync(opts);
}

function sync(opts = {}) {
    const run = () => runSync(opts);
    syncChain = syncChain.then(run, run);
    return syncChain;
}

async function runSync(opts = {}) {
    if (!serverOrder.value && !cart.value.length && !opts.force) return null;

    error.value = "";
    if (!opts.silent) syncing.value = true;
    draftState.value = "saving";
    try {
        if (!serverOrder.value) {
            serverOrder.value = await OrderingApi.openOrder(
                {
                    order_type: orderType.value,
                    table_label: tableLabel.value || null,
                    ...(tableSession.value
                        ? { table_session_id: tableSession.value.id }
                        : {}),
                    ...customerAttachment(),
                    ...deliveryAttachment(),
                },
                { toast: opts.toast !== false && !opts.silent },
            );
        }
        serverOrder.value = await OrderingApi.updateOrder(
            serverOrder.value.id,
            {
                order_type: orderType.value,
                table_label: tableLabel.value || null,
                // A deal still waiting to be replayed is left out: its price is
                // a share the server allocates, and syncItems would strip the
                // link and re-price the components à la carte.
                items: cart.value
                    .filter((r) => !r.localCombo)
                    .map((r) => r.payload),
                ...customerAttachment(),
                ...deliveryAttachment(),
            },
            { toast: opts.toast !== false && !opts.silent },
        );
        await replayLocalCombos(opts);
        draftState.value = "saved";
        return serverOrder.value;
    } catch (e) {
        draftState.value = "error";
        // A background save that fails says so through the badge alone —
        // offline or a blip should not paint red text under the totals while
        // the cashier is still ringing items up.
        if (!opts.silent)
            showError(e.response?.data?.message || "Failed to save the order.");
        throw e;
    } finally {
        if (!opts.silent) syncing.value = false;
    }
}

/**
 * Put the deals a local cart is carrying onto the order that has just been
 * committed. Each is added by its choices, so the server builds and prices it
 * exactly as it would have at the till.
 */
async function replayLocalCombos(opts = {}) {
    const pending = [];
    const seen = new Set();
    for (const row of cart.value) {
        if (!row.localCombo || seen.has(row.localCombo.key)) continue;
        seen.add(row.localCombo.key);
        pending.push(row.localCombo);
    }
    if (!pending.length) return;

    for (const combo of pending) {
        // Deals still waiting are held aside: rebuilding from the server would
        // otherwise drop the ones it has not been told about yet.
        const stillLocal = cart.value.filter(
            (r) => r.localCombo && r.localCombo.key !== combo.key,
        );
        serverOrder.value = await OrderingApi.addCombo(
            serverOrder.value.id,
            {
                combo_id: combo.combo_id,
                quantity: combo.quantity ?? 1,
                choices: combo.choices,
            },
            { toast: opts.toast !== false && !opts.silent },
        );
        // The server's copy is authoritative now — its keys and shares replace
        // the preview's, and this deal loses its pending marker with it. Doing
        // this per deal keeps the replay resumable: if a later one fails, the
        // ones already added are on the order exactly once.
        rebuildCartFromServer();
        cart.value.push(...stillLocal);
    }
    persistLocalDraft();
}

function retryDraftSave() {
    flushDraft({ force: true }).catch(() => {});
}

// ---------------------------------------------------------------------------
// The draft lives on this device until the cashier commits it. Ringing items
// up must not create an order row: that burns an order number, puts a bill the
// guest has not agreed to under Unpaid, and leaves a stranded open order behind
// every abandoned cart. So the cart is written to this browser — surviving a
// reload, a crash and a closed tab — and only Hold, Send to kitchen, Charge,
// Applying a discount or adding a deal turns it into a real order on the server.
// Once it IS a real order, edits are synced back to it as before.
// ---------------------------------------------------------------------------
function draftKey() {
    const tenant = auth.tenant?.id ?? auth.user?.tenant_id ?? 0;
    // Per cashier: the next person to sign in at this terminal must not
    // inherit someone else's cart.
    return `pos.draft.${tenant}.${auth.user?.id ?? 0}`;
}

function persistLocalDraft() {
    try {
        if (!cart.value.length && !serverOrder.value) {
            localStorage.removeItem(draftKey());
            return;
        }
        localStorage.setItem(
            draftKey(),
            JSON.stringify({
                // Set once the draft has been committed; the server copy then
                // wins on restore, because the kitchen may have moved on.
                order_id: serverOrder.value?.id ?? null,
                order_type: orderType.value,
                table_label: tableLabel.value,
                table_session_id: tableSession.value?.id ?? null,
                customer: attachedCustomer.value,
                address: attachedAddress.value,
                delivery_zone_id: zoneId.value || null,
                rider_id: riderId.value || null,
                // Rows, not bare payloads: a deal waiting to be replayed has to
                // survive the reload along with the lines it drew.
                lines: cart.value.map((r) => ({
                    payload: r.payload,
                    local_combo: r.localCombo ?? null,
                })),
                saved_at: Date.now(),
            }),
        );
    } catch (e) {
        // Storage can be unavailable (private mode); the till still works.
    }
}
function clearLocalDraft() {
    try {
        localStorage.removeItem(draftKey());
    } catch (e) {
        /* nothing to clean up */
    }
}
// Committing the draft stamps the order id into it, so a reload after a Hold
// comes back to the real order rather than to a stale copy of its lines.
watch(() => serverOrder.value?.id ?? null, persistLocalDraft);

async function restoreLocalDraft() {
    let raw = null;
    try {
        raw = localStorage.getItem(draftKey());
    } catch (e) {
        return;
    }
    if (!raw) return;

    let draft;
    try {
        draft = JSON.parse(raw);
    } catch (e) {
        clearLocalDraft();
        return;
    }

    if (draft.order_id) {
        // It had already been committed. Ask the server what became of it
        // before showing anything.
        const existing = await OrderingApi.order(draft.order_id).catch(() => null);

        // Paid or voided since (on this till, another tab or another PC):
        // the sale is finished. Bringing its lines back as a new cart sold
        // the same items twice, and charging that cart's old order answered
        // "This order is not open." Drop the draft and say so instead.
        if (existing && existing.status && existing.status !== "open") {
            clearLocalDraft();
            notify.info(
                existing.status === "voided"
                    ? `Order #${existing.order_number} was voided, so it was not restored.`
                    : `Order #${existing.order_number} was already paid, so it was not restored.`,
                { duration: 6000 },
            );
            return;
        }

        // Still open: take the server's copy — it knows what was fired,
        // discounted or part-paid since.
        if (existing && (await resumeOrder(draft.order_id, { quiet: true }))) {
            showToast(`Order #${serverOrder.value?.order_number} restored.`);
            return;
        }
        // Deleted, or the server could not be reached — fall through and
        // keep the lines, so nothing the cashier rang up is lost.
    }

    orderType.value = draft.order_type || DEFAULT_ORDER_TYPE;
    selectTableByLabel(draft.table_label);
    attachedCustomer.value = draft.customer ?? null;
    attachedAddress.value = draft.address ?? null;
    zoneId.value = draft.delivery_zone_id ?? "";
    riderId.value = draft.rider_id ?? "";
    cart.value = (draft.lines || []).map((row) => {
        const payload = row?.payload ?? row;
        const { name, est_unit, est_addons, modifiers } =
            buildDisplay(payload);
        return {
            name,
            est_unit,
            est_addons,
            modifiers,
            quantity: payload.quantity || 1,
            payload,
            ...(row?.local_combo ? { localCombo: row.local_combo } : {}),
        };
    });
    draftState.value = cart.value.length ? "local" : "idle";
    if (cart.value.length) showToast("Unfinished cart restored.");
}

function warnUnsaved(e) {
    // Only an order that is already on the server can be left half-written;
    // an uncommitted cart is on this device and comes back on its own.
    if (
        serverOrder.value &&
        (draftState.value === "pending" || draftState.value === "saving")
    ) {
        e.preventDefault();
        e.returnValue = "";
    }
}
onMounted(() => window.addEventListener("beforeunload", warnUnsaved));
onBeforeUnmount(() => {
    window.removeEventListener("beforeunload", warnUnsaved);
    if (autosaveTimer) flushDraft({ silent: true }).catch(() => {});
});

const rowTotal = (r) => (r.est_unit + (r.est_addons || 0)) * r.quantity;
const estSubtotal = computed(() =>
    cart.value.reduce((s, r) => s + rowTotal(r), 0),
);
const displaySubtotal = computed(
    () => serverOrder.value?.subtotal ?? estSubtotal.value,
);

/*
 * Tax on a cart that is still only on this device, worked out exactly as
 * BillCalculator does: each line by its item's tax, exclusive tax added on
 * top, inclusive tax extracted for show. Without it the cart and the Charge
 * button quoted the pre-tax figure until the order reached the server.
 */
const taxById = computed(() =>
    Object.fromEntries((menu.value.taxes || []).map((t) => [t.id, t])),
);
function rowTaxRule(r) {
    const comboTaxId = r.payload?.combo_id ? combos.value.find((c) => c.id === r.payload.combo_id)?.tax_id : null;
    const variantId = r.payload?.halves?.[0]?.variant_id ?? r.payload?.variant_id;
    const taxId = comboTaxId || variantById.value[variantId]?.tax_id;
    return taxId ? taxById.value[taxId] ?? null : null;
}
const estTax = computed(() => {
    let inclusive = 0;
    let exclusive = 0;
    for (const r of cart.value) {
        const rule = rowTaxRule(r);
        const net = rowTotal(r);
        const rate = Number(rule?.rate || 0);
        if (rate <= 0 || net <= 0) continue;
        if (rule.is_inclusive) inclusive += net - Math.round(net / (1 + rate / 100));
        else exclusive += Math.round((net * rate) / 100);
    }
    return { inclusive, exclusive };
});
const roundToIncrement = (value) => {
    const inc = Number(menu.value.rounding_increment ?? 100);
    return inc > 0 ? Math.round(value / inc) * inc : value;
};
// What the cart comes to before the server has priced it.
const estTotal = computed(() =>
    roundToIncrement(estSubtotal.value + estTax.value.exclusive + deliveryFee.value),
);

const displayDiscount = computed(() => serverOrder.value?.discount_total ?? 0);
const displayTaxExclusive = computed(
    () => serverOrder.value?.tax_exclusive ?? estTax.value.exclusive,
);
const displayTaxInclusive = computed(
    () => serverOrder.value?.tax_inclusive ?? estTax.value.inclusive,
);
/*
 * Delivery: the zone's fee rides on the bill, and the order can leave with a
 * rider UNPAID — cash on delivery — instead of being charged at the till.
 * Riders are fetched the first time the type is switched to delivery.
 */
const isDelivery = computed(() => orderType.value === "delivery");
// An order already on the road cannot be sent a second time. Its zone and
// rider remain editable until delivery is completed.
const outWithRider = computed(() => ["out", "delivered"].includes(serverOrder.value?.delivery?.status));
const deliveryLocked = computed(() => serverOrder.value?.delivery?.status === "delivered");
const riders = ref([]);
const ridersLoaded = ref(false);
const riderId = ref("");
const sendingOut = ref(false);

// The riders list is the board's summary rows: `rider_id` / `rider` (name),
// plus what each is carrying — worth a glance before handing over another run.
const riderOptions = computed(() =>
    riders.value.map((r) => ({
        value: r.rider_id,
        label: r.branch ? `${r.rider} · ${r.branch}` : r.rider,
        hint: r.orders_out ? `${r.orders_out} out` : r.phone || "",
    })),
);

async function loadRiders() {
    if (ridersLoaded.value) return;
    try {
        riders.value = await DeliveryApi.riders({ active_only: 1 });
        ridersLoaded.value = true;
    } catch (_) {
        riders.value = [];
    }
}

watch(isDelivery, (on) => {
    if (on) loadRiders();
});

/*
 * The zone decides the fee. A saved address suggests its zone when the
 * customer is attached; the cashier can pick or change it here — a phone
 * order with nobody on file still needs one. It rides on the order as
 * `delivery_zone_id`, so the server prices the same zone the screen shows.
 */
const zones = ref([]);
const zonesLoaded = ref(false);
const zoneId = ref("");

const zoneOptions = computed(() =>
    zones.value.map((z) => ({
        value: z.id,
        label: z.branch ? `${z.name} · ${z.branch}` : z.name,
        hint: z.delivery_fee ? `+${format(z.delivery_fee)}` : "Free",
    })),
);

async function loadZones() {
    if (zonesLoaded.value) return;
    try {
        zones.value = await DeliveryApi.zones({ active_only: 1 });
        zonesLoaded.value = true;
    } catch (_) {
        zones.value = [];
    }
}

watch(isDelivery, (on) => {
    if (on) loadZones();
});

// Attaching an address suggests its zone — but never overrides one the
// cashier has already picked by hand.
watch(attachedAddress, (address) => {
    if (address?.delivery_zone_id && !zoneId.value) zoneId.value = address.delivery_zone_id;
});

function chooseZone(id) {
    zoneId.value = id ?? "";
    queueDraftSave();
}

function chooseRider(id) {
    riderId.value = id ?? "";
    queueDraftSave();
}

const selectedZone = computed(
    () => zones.value.find((z) => String(z.id) === String(zoneId.value)) || null,
);

// Server-side once the order is committed; until then, from the picked zone
// (or the attached address's).
const deliveryFee = computed(() => {
    if (!isDelivery.value) return 0;
    if (serverOrder.value) return serverOrder.value.delivery_fee ?? 0;
    if (selectedZone.value) return Number(selectedZone.value.delivery_fee) || 0;
    return Number(attachedAddress.value?.delivery_fee) || 0;
});
const deliveryZone = computed(
    () =>
        serverOrder.value?.delivery_zone ??
        selectedZone.value?.name ??
        attachedAddress.value?.zone ??
        "",
);

/** What the till sends about where a delivery is going. */
function deliveryAttachment() {
    if (!isDelivery.value) return { delivery_zone_id: null, rider_id: null };
    return {
        delivery_zone_id: zoneId.value || null,
        rider_id: riderId.value || null,
    };
}

const displayTotal = computed(
    () => serverOrder.value?.total ?? estTotal.value,
);

const displayPaid = computed(() => serverOrder.value?.amount_paid ?? 0);

const displayDue = computed(() => {
    const total = serverOrder.value?.total ?? estTotal.value;
    const paid = serverOrder.value?.amount_paid ?? 0;
    return Math.max(0, total - paid);
});
/**
 * Apply the figure in the discount field, as it is typed.
 *
 * The flow is otherwise the old button's: a discount goes on a real order, so
 * an uncommitted cart is committed first, then the discount is applied. It is
 * still recorded against the cashier on the server — just without asking for a
 * reason. Clearing the field takes a discount already on the bill back off.
 * The API takes a percentage as a whole number and an amount in paisa.
 */
let discountTimer = null;

// What is wrong with the figure in the discount field, worked out as it is
// typed and for the mode it is in — so the message is immediate, names the
// actual problem, and cannot linger after the value or the Rs/% switch
// changes. Nothing invalid is sent to the server.
const discountServerError = autoHideRef('');
const discountProblem = computed(() => {
    const typed = inlineDiscount.value.value;
    if (typed === "" || typed === null) return "";
    const raw = Number(typed);
    if (!Number.isFinite(raw)) return "Enter a number.";
    if (raw < 0) return "A discount cannot be negative.";
    if (inlineDiscount.value.type === "percent") {
        if (raw > 100) return "A percentage discount cannot be more than 100.";
    } else if (displaySubtotal.value > 0 && Math.round(raw * 100) > displaySubtotal.value) {
        return `The discount cannot be more than the order subtotal (${format(displaySubtotal.value)}).`;
    }
    return "";
});
const discountMessage = computed(() => discountProblem.value || discountServerError.value);
// Set while the field is being filled FROM an order (resume, reset), so that
// showing a discount does not send it straight back to the server.
let fillingDiscount = false;

async function applyInlineDiscount() {
    if (!canDiscount.value) return;
    if (!cart.value.length && !serverOrder.value) return;

    const typed = inlineDiscount.value.value;
    const raw = typed === "" || typed === null ? 0 : Number(typed);
    if (discountProblem.value) return;

    const isPercent = inlineDiscount.value.type === "percent";

    const value = isPercent ? Math.round(raw) : Math.round(raw * 100);

    // Nothing to take off, and nothing on the bill to remove: leave it.
    if (value === 0 && !serverOrder.value?.discount_type) return;
    // Already exactly this — the server does not need telling twice.
    if (
        serverOrder.value
        && serverOrder.value.discount_type === inlineDiscount.value.type
        && Number(serverOrder.value.discount_value) === value
    ) return;

    if (!serverOrder.value) {
        try {
            await flushDraft({ force: true, toast: false });
        } catch (e) {
            return;
        }
    }

    try {
        serverOrder.value = await OrderingApi.discount(
            serverOrder.value.id,
            { type: inlineDiscount.value.type, value },
            { toast: false },
        );
    } catch (e) {
        discountServerError.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0]
            || e.response?.data?.message
            || "Could not apply that discount.";
    }
}

// A short pause after the last keystroke, so "15" is one discount, not "1"
// and then "15".
watch(
    () => [inlineDiscount.value.type, inlineDiscount.value.value],
    () => {
        discountServerError.value = "";
        if (fillingDiscount) return;
        clearTimeout(discountTimer);
        discountTimer = setTimeout(applyInlineDiscount, 700);
    },
);
onBeforeUnmount(() => clearTimeout(discountTimer));

/** Show the discount an order already carries in the field. */
function fillDiscountFrom(order) {
    fillingDiscount = true;
    const manual = order?.discount_type && order.discount_type !== "rule";
    inlineDiscount.value = manual
        ? {
              type: order.discount_type,
              value: order.discount_value == null
                  ? ""
                  : String(order.discount_type === "percent" ? order.discount_value : order.discount_value / 100),
          }
        : { type: "amount", value: "" };
    // Released after Vue has run the watcher for this change.
    nextTick(() => { fillingDiscount = false; });
}

/**
 * A delivery order goes out with the chosen rider, unpaid. The server fires
 * the kitchen, opens the run on the delivery board and marks it out; the
 * bill stays open until the rider marks it delivered (cash on delivery) —
 * or it can still be charged here first for a prepaid delivery.
 */
async function sendWithRider() {
    if (sendingOut.value || outWithRider.value) return;
    if (!cart.value.length && !hasFired.value) return;

    if (!zoneId.value && !attachedAddress.value?.delivery_zone_id) {
        showError("Pick a delivery zone first.");
        return;
    }
    if (!riderId.value) {
        showError("Choose a rider to send it with.");
        return;
    }
    if (!requireDeliveryDetails()) return;

    error.value = "";
    sendingOut.value = true;
    try {
        await flushDraft({ force: true, toast: false });
        const order = await OrderingApi.sendOut(serverOrder.value.id, {
            rider_id: riderId.value,
            dispatch: kitchenDispatch.value,
        }, { toast: false });

        // The slip goes with the food: one KOT for everything on the order.
        if (sendsToPrint.value) {
            const round = Math.max(
                1,
                ...(order.items || []).map((l) => l.fired_round || 1),
            );
            printKitchenTicket(order, round, {
                title: `KOT #${order.order_number} - Delivery`,
                copies: 1,
                header: printHeader.value,
            });
        }

        showToast(
            `Order #${order.order_number} is out with ${order.delivery?.rider || "the rider"} — ${format(order.total)} to collect.`,
            4000,
        );

        // The order has left the building: the till is cleared for the next
        // customer. The bill stays open under Unpaid (and on the Delivery
        // board) until the rider marks it delivered or it is charged here.
        resetOrder();
    } catch (e) {
        showError(e.response?.data?.message || "Could not send the order out.");
    } finally {
        sendingOut.value = false;
    }
}

async function sendToKitchen() {
    if (!cart.value.length) return;
    if (!requireTable()) return;
    error.value = "";
    confirming.value = true;
    try {
        await flushDraft({ force: true, toast: false });
        await OrderingApi.confirm(serverOrder.value.id, {
            dispatch: kitchenDispatch.value,
        }, { toast: false });
        serverOrder.value = await OrderingApi.order(serverOrder.value.id);

        const newRound = firedLines.value.length
            ? Math.max(...firedLines.value.map((l) => l.fired_round || 1))
            : null;

        const sent = serverOrder.value;
        showToast(
            `Order #${sent.order_number} sent to the kitchen — Table ${sent.table_label || tableLabel.value}. Find it under Unpaid or on the floor plan.`,
            4000,
        );

        // The round is with the kitchen: the till is cleared for the next
        // customer, the same as a delivery handed to a rider. The bill stays
        // open on its table (Unpaid / floor plan) for the next round or the
        // charge.
        resetOrder();

        if (newRound && sendsToPrint.value) {
            printKitchenTicket(sent, newRound, {
                title: `KOT #${sent.order_number} - Round ${newRound}`,
                copies: 1,
                header: printHeader.value,
            });
        }
    } catch (e) {
        showError(e.response?.data?.message || "Failed to send to kitchen.");
    } finally {
        confirming.value = false;
    }
}

/**
 * Settle a live order straight from the Orders dialog.
 *
 * A bill cannot be charged from a list, because the payment dialog prices
 * whatever is on the screen — so the order is brought onto the screen first
 * and paid there. To the cashier it reads as one action: press Settle, and the
 * payment dialog is what comes up.
 */
/**
 * The table visit to free once the bill on screen has been paid.
 *
 * "Settle and free table" is two steps that cannot be one call: the money goes
 * through the payment dialog, which the cashier has yet to fill in. So the
 * intent is parked here and acted on when that payment succeeds — and cleared
 * on any other route out, so a table is never freed because of a button
 * pressed on some earlier order.
 */
const freeTableAfterPay = ref(null);

/*
 * The same idea for a COD delivery paid from the Orders dialog: once the
 * payment goes through, the rider's run is closed — marked delivered and
 * settled — so it leaves the delivery board and the live list together.
 * Holds { riderId, runId }.
 */
const settleRunAfterPay = ref(null);

async function settleFromOrders(o, { thenFreeTable = false, thenSettleRun = false } = {}) {
    if (!await resumeBill(o)) {
        freeTableAfterPay.value = null;
        settleRunAfterPay.value = null;

        return;
    }

    freeTableAfterPay.value = thenFreeTable ? o.table_session_id ?? null : null;
    settleRunAfterPay.value = thenSettleRun && o.delivery?.rider_id
        ? { riderId: o.delivery.rider_id, runId: o.delivery.id }
        : null;
    bills.value.open = false;
    await openPay();
}

/**
 * Take a rider's cash for one delivery, from the Orders dialog.
 *
 * An order already out of the building is not charged at the counter — the
 * money is in the rider's pocket. This settles that ONE run through the same
 * endpoint the delivery board uses, which posts the COD sale, marks the run
 * delivered and drops the cash into the open drawer as a cash_in movement.
 *
 * `received_amount` is deliberately not sent: the API then settles at its own
 * computed figure rather than checking one the till guessed at.
 */
async function settleDeliveryFromOrders(o) {
    const run = o.delivery;
    if (!run?.rider_id || busyDelivery.value) return;

    busyDelivery.value = true;
    try {
        const res = await DeliveryApi.settleRider(run.rider_id, {
            delivery_ids: [run.id],
        });
        showToast(
            `Order #${o.order_number} settled — ${format(res.amount)} taken from ${run.rider || "the rider"}.`,
            4000,
        );
        await loadOpenBills();
    } catch (e) {
        showError(
            e.response?.data?.message || "Could not take that rider's cash.",
        );
    } finally {
        busyDelivery.value = false;
    }
}
const busyDelivery = ref(false);

/**
 * Free a table from the Orders dialog.
 *
 * The visit stays open after the bill is settled so the floor plan can show
 * the table as billed; somebody still has to close it. That was the waiter's
 * job on the floor plan alone, which left a cashier who had just taken the
 * money with no way to finish the job in front of them.
 *
 * The API refuses while any order on the visit is unpaid, so nothing can be
 * freed out from under a live bill.
 */
async function closeTableFromOrders(o) {
    if (!o.table_session_id || busyDelivery.value) return;

    busyDelivery.value = true;
    try {
        await TablesApi.closeSession(o.table_session_id);
        showToast(`Table ${o.table_label || ""} is free.`);
        await loadOpenBills();
    } catch (e) {
        showError(
            e.response?.data?.message || "Could not close that table.",
        );
    } finally {
        busyDelivery.value = false;
    }
}

async function handOverFromOrders(o) {
    if (busyDelivery.value) return;

    busyDelivery.value = true;
    try {
        await OrderingApi.handOver(o.id);
        showToast(`Order #${o.order_number} dispatched.`);
        await loadOpenBills();
    } catch (e) {
        showError(
            e.response?.data?.message || "Could not dispatch that order.",
        );
    } finally {
        busyDelivery.value = false;
    }
}

async function openPay() {
    if (!canTakePayment.value) {
        showError("Your role can send orders but not take payment. Ask a cashier to charge it.");
        return;
    }
    if (!hasSession.value) return;
    if ((!cart.value.length && !hasFired.value) || displayDue.value === 0)
        return;
    if (!requireTable()) return;
    if (!requireDeliveryDetails()) return;
    // Never charge against a stale draft — write the cart through first.
    try {
        await flushDraft({ force: true, toast: false });
    } catch (e) {
        return;
    }
    payDialog.value = { open: true, busy: false, error: "", key: newPaymentKey() };
}
function newPaymentKey() {
    return globalThis.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`;
}
async function onPay(payments) {
    if (payDialog.value.busy) return;
    payDialog.value.busy = true;
    payDialog.value.error = "";
    const wasAlreadyFired = hasFired.value;

    try {
        payDialog.value.key ??= newPaymentKey();
        const res = await OrderingApi.pay(serverOrder.value.id, {
            payments,
            kitchen_dispatch: kitchenDispatch.value,
        }, { toast: false, headers: { "Idempotency-Key": payDialog.value.key } });

        // A delivery charged with a rider picked leaves with that rider as
        // part of the same tap: the run is opened, assigned and marked out.
        // Cash tendered as "cash on delivery" stays with the rider until they
        // settle at the board — it never lands in the drawer here.
        let riderNote = res?.data?.delivery?.rider || "";
        if (isDelivery.value && riderId.value && !outWithRider.value) {
            try {
                const sent = await OrderingApi.sendOut(serverOrder.value.id, {
                    rider_id: riderId.value,
                    dispatch: kitchenDispatch.value,
                }, { toast: false });
                riderNote = sent.delivery?.rider || "";
                if (res?.data) res.data.delivery = sent.delivery;
            } catch (e2) {
                notify.error(
                    e2.response?.data?.message ||
                        "Paid, but the order could not be handed to the rider — assign it from the Delivery board.",
                );
            }
        }

        // "Settle and free table" — the bill is paid, so the visit can go.
        // Failing here must not swallow the payment, which has already gone
        // through: the table simply stays occupied and says so.
        if (freeTableAfterPay.value) {
            const session = freeTableAfterPay.value;
            freeTableAfterPay.value = null;
            try {
                await TablesApi.closeSession(session);
            } catch (e2) {
                notify.error(
                    e2.response?.data?.message
                        || "Paid, but the table could not be freed — close it from the floor plan.",
                );
            }
        }

        // A COD delivery paid from the Orders dialog: the money is in, so the
        // rider's run is done. The bill is already paid, so the run settles
        // at zero — no second cash movement, just delivered and closed. As
        // with the table, a failure here must not undo the payment.
        if (settleRunAfterPay.value) {
            const { riderId: runRider, runId } = settleRunAfterPay.value;
            settleRunAfterPay.value = null;
            try {
                await DeliveryApi.settleRider(runRider, { delivery_ids: [runId] });
            } catch (e2) {
                notify.error(
                    e2.response?.data?.message
                        || "Paid, but the delivery run could not be closed — settle it from the delivery board.",
                );
            }
        }

        const change = payments.reduce((s, p) => s + (p.change || 0), 0);
        const invoice = res?.data?.invoice?.invoice_number || "";
        payDialog.value.open = false;
        // Straight back to the till. The table is freed from the floor plan
        // and a delivery is closed from the board, the same as any other bill.
        showToast(paidSummary({ invoice, change, rider: riderNote }), change ? 6000 : 3500);
        const freshOrder = res?.data ?? serverOrder.value;
        const wantKot = !wasAlreadyFired && sendsToPrint.value;
        const receipt = printReceiptOn.value ? res?.receipt : null;

        resetOrder();
        if (wantKot && receipt) {
            printKitchenAndReceipt(freshOrder, null, receipt, {
                title: `Order #${freshOrder.order_number} - KOT + Receipt`,
                header: printHeader.value,
            });
        } else if (wantKot) {
            printKitchenTicket(freshOrder, null, {
                title: `KOT #${freshOrder.order_number}`,
                header: printHeader.value,
            });
        } else if (receipt) {
            printReceipt(receipt, {
                title: `Receipt ${invoice}`,
            });
        }
    } catch (e) {
        if (!navigator.onLine || !e.response) {
            await Offline.queueOrder({
                order_id: serverOrder.value?.id ?? null,
                idempotency_key: payDialog.value.key,
                order: {
                    order_type: orderType.value,
                    table_label: tableLabel.value || null,
                    ...(tableSession.value
                        ? { table_session_id: tableSession.value.id }
                        : {}),
                    ...(attachedCustomer.value
                        ? { customer_id: attachedCustomer.value.id }
                        : {}),
                },
                items: cart.value.map((r) => r.payload),
                payments,
            });
            offline.value.pending = await Offline.pendingCount();
            freeTableAfterPay.value = null;
            settleRunAfterPay.value = null;
            payDialog.value.open = false;
            const offlineChange = payments.reduce((s, p) => s + (p.change || 0), 0);
            showToast(paidSummary({ invoice: "", change: offlineChange, rider: "" }), offlineChange ? 6000 : 3500);
            offline.value.notice =
                "Saved on this device — it will sync when the connection returns.";
            resetOrder();
            return;
        }
        // The order was closed elsewhere — usually paid on another till or
        // tab that had the same bill open. Nothing was charged here. Say
        // what happened and clear the screen, instead of leaving a paid
        // order on it that answers every Pay with "This order is not open."
        if (e.response?.status === 422 && e.response?.data?.errors?.order && serverOrder.value?.id) {
            const closed = await OrderingApi.order(serverOrder.value.id).catch(() => null);
            const status = closed?.status ?? closed?.data?.status;
            if (status === "completed" || status === "voided") {
                const number = closed?.order_number ?? closed?.data?.order_number ?? serverOrder.value.order_number;
                payDialog.value.open = false;
                freeTableAfterPay.value = null;
                settleRunAfterPay.value = null;
                resetOrder();
                notify.warning(
                    status === "completed"
                        ? `Order #${number} was already paid (on another till or tab). Nothing was charged again. Reprint it from Sale history if needed.`
                        : `Order #${number} was voided on another till. Nothing was charged.`,
                    { duration: 8000 },
                );
                await loadOpenBills();
                return;
            }
        }
        const message =
            e.response?.data?.errors?.payments?.[0] ||
            e.response?.data?.message ||
            "Payment failed.";
        payDialog.value.error = message;
        payDialog.value.key = newPaymentKey();
        notify.error(message);
    } finally {
        payDialog.value.busy = false;
    }
}

function resetOrder() {
    clearTimeout(autosaveTimer);
    autosaveTimer = null;
    draftState.value = "idle";
    cart.value = [];
    serverOrder.value = null;
    clearLocalDraft();
    tableLabel.value = "";
    selectedTableId.value = "";
    error.value = "";
    attachedCustomer.value = null;
    attachedAddress.value = null;
    tableSession.value = null;
    zoneId.value = "";
    riderId.value = "";
    orderType.value = DEFAULT_ORDER_TYPE;
    itemSearch.value = "";
    activeCat.value = "all";
    cartOpen.value = false;
    fillDiscountFrom(null);
    loadOpenBills();
    refreshTables();
}

function onOrderVoided(order) {
    if (serverOrder.value && serverOrder.value.id === order.id) resetOrder();
    else refreshTables();
}

/** Local calendar date as YYYY-MM-DD, to match the server's whereDate. */
function todayStamp() {
    const d = new Date();
    const pad = (n) => String(n).padStart(2, "0");
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

async function loadOpenBills() {
    bills.value.loading = true;
    try {
        const [todays, deliveries, tables, takeaways] = await Promise.all([
            // Today's service. This is a working list of bills to pick back up
            // during this shift, not every order ever left open — one
            // forgotten last week would otherwise sit in it for good. Older
            // ones are still reachable from the History tab.
            OrderingApi.orderList({ status: "open", from: todayStamp() }),
            // …except a delivery whose run has not been settled, whatever the
            // date and whatever the ORDER's own status. A run dispatched at
            // eleven at night is still on the board at one in the morning, and
            // a COD bill charged at the till reads as `completed` the moment
            // it is charged while the rider is still carrying that cash. Both
            // are things somebody still has to settle, and filtering on the
            // order's status alone hid them.
            OrderingApi.orderList({ delivery_unsettled: 1 }),
            // …and a dine-in whose TABLE is still occupied. A settled bill
            // leaves the visit open until somebody frees the table, and that
            // is a job the cashier can do from here — but only while the order
            // is still in front of them.
            OrderingApi.orderList({ table_open: 1 }),
            OrderingApi.orderList({ awaiting_dispatch: 1 }),
        ]);

        const byId = new Map();
        for (const o of [...todays.data, ...deliveries.data, ...tables.data, ...takeaways.data]) byId.set(String(o.id), o);
        bills.value.rows = [...byId.values()];
    } catch (e) {
        bills.value.rows = [];
    } finally {
        bills.value.loading = false;
    }
}
/** The Orders dialog: what is live now, and what has already been rung up. */
async function openOrders() {
    bills.value.open = true;
    await loadOpenBills();
}
// What "Unpaid" means: someone else's parked bill you could pick up. The one
// already on this screen is not that — the autosaved draft would otherwise
// show up in the list the moment the first item was rung in — and neither is a
// draft whose lines were all cleared, which has nothing left to resume.
const openBills = computed(() =>
    bills.value.rows.filter(
        (b) =>
            b.items_count > 0 &&
            String(b.id) !== String(serverOrder.value?.id ?? ""),
    ),
);
const openBillCount = computed(() => openBills.value.length);
// Opening another bill replaces what is on the screen. The cart is autosaved,
// so nothing is lost either way — but the cashier still has to say whether the
// order they are leaving is being parked or thrown away.
const switchDialog = ref({ open: false, bill: null, busy: false, error: "" });

/** Put a bill on the screen, replacing whatever was there. */
async function openBill(b) {
    resetOrder();
    const opened = await resumeOrder(b.id, { quiet: true });
    if (!opened) notify.error(`Order #${b.order_number} is no longer open.`);
    return opened;
}

/**
 * Put a bill on the screen. Returns whether it actually got there — Settle in
 * the Orders dialog opens the payment dialog straight afterwards, and must not
 * do so when the switch was refused or is still waiting on an answer.
 */
async function resumeBill(b) {
    bills.value.open = false;
    // Already the order on screen: opening it again would only re-fetch it.
    if (String(b.id) === String(serverOrder.value?.id ?? "")) return true;

    // An order that is already on the books needs no decision: it stays in the
    // live list whatever happens here, so nothing can be lost by leaving it.
    // Just write any edit still in the debounce through, and switch.
    if (serverOrder.value) {
        try {
            await flushDraft({ toast: false });
        } catch (e) {
            return false;
        }

        return await openBill(b);
    }

    // Only an uncommitted cart raises a question — it lives on this device
    // alone, so walking away from it is the one way to lose it.
    if (cart.value.length) {
        switchDialog.value = { open: true, bill: b, busy: false, error: "" };

        return false;
    }

    return await openBill(b);
}

/** mode: "hold" keeps the current order's lines, "clear" drops them. */
async function switchToBill(mode) {
    const target = switchDialog.value.bill;
    if (!target || switchDialog.value.busy) return;

    switchDialog.value.busy = true;
    switchDialog.value.error = "";
    try {
        if (mode === "hold") {
            // Commits it — deals replayed and all — so it lands under Unpaid
            // to come back to.
            await flushDraft({ toast: false });
        } else {
            // It only ever lived on this device, so letting it go is purely
            // local; openBill clears what this browser was holding.
            cart.value = [];
        }
        const leaving = serverOrder.value?.order_number;
        const opened = await openBill(target);
        switchDialog.value.open = false;
        // Someone settled it while this dialog was up; openBill has said so.
        if (!opened) return;
        showToast(
            mode === "hold" && leaving
                ? `Order #${leaving} held — opened #${target.order_number}.`
                : `Opened order #${target.order_number}.`,
        );
    } catch (e) {
        const message = e.response?.data?.message || "Could not switch orders.";
        switchDialog.value.error = message;
        notify.error(message);
    } finally {
        switchDialog.value.busy = false;
    }
}

function openCustomer() {
    customerDialog.value.open = true;
}

function openDeliveryDetails() {
    deliveryDetails.value = { open: true, busy: false, error: "" };
}

/**
 * Put the typed delivery details on the order.
 *
 * They are free text on the order row, so none of them is in the set the API
 * locks once a run is on the road — which is the whole point: a rider who has
 * already left can still be told where they are going.
 */
async function saveDeliveryDetails(details) {
    deliveryDetails.value.busy = true;
    deliveryDetails.value.error = "";
    try {
        // A delivery with nothing rung in yet has no order to write to; commit
        // the draft first so there is one.
        await flushDraft({ force: true, toast: false });

        if (!serverOrder.value) {
            deliveryDetails.value.error = "Ring something in before setting the delivery details.";

            return;
        }

        serverOrder.value = await OrderingApi.updateOrder(
            serverOrder.value.id,
            details,
            { toast: false },
        );
        deliveryDetails.value.open = false;
        showToast("Delivery details saved.");
    } catch (e) {
        deliveryDetails.value.error =
            e.response?.data?.message || "Could not save the delivery details.";
    } finally {
        deliveryDetails.value.busy = false;
    }
}
async function onCustomerAttached({ customer, address, redeemed }) {
    try {
        attachedCustomer.value = customer;
        attachedAddress.value = address ?? null;
        if (serverOrder.value) {
            serverOrder.value = await OrderingApi.updateOrder(
                serverOrder.value.id,
                {
                    customer_id: customer.id,
                    customer_address_id: address?.id ?? null,
                    customer_name: customer.name,
                    customer_phone: customer.phone,
                },
                { toast: false },
            );
            draftState.value = "saved";
        } else if (cart.value.length) {
            queueDraftSave();
        }
    } catch (e) {
        showError(e.response?.data?.message || "Could not attach that customer.");
        return;
    }
    if (!redeemed) showToast(`${customer.name || customer.phone} attached.`);
    if (!redeemed) customerDialog.value.open = false;
}

/**
 * The one line shown once a bill is paid. Change comes first and loudest —
 * it is the only figure the cashier still has to act on.
 */
function paidSummary({ invoice, change, rider }) {
    const parts = [];
    if (change > 0) parts.push(`Change ${format(change)}`);
    parts.push(invoice ? `Paid · ${invoice}` : "Paid");
    if (rider) parts.push(`Out with ${rider}`);
    return parts.join("  ·  ");
}

// The dropdown's free/seated hints go stale as bills open and close. A plan
// without the Tables module has no tables to fetch.
async function refreshTables() {
    if (!auth.hasModule("tables")) {
        tables.value = [];
        return;
    }
    try {
        tables.value = await TablesApi.tables();
    } catch (_) {
        // Keep the list we have.
    }
}

/**
 * A customer picked from the search inside the payment dialog. Same attach
 * as the customer dialog, with their default address if they have one.
 */
function attachFromPayment(customer) {
    const addresses = customer.addresses || [];
    const address = addresses.find((a) => a.is_default) ?? addresses[0] ?? null;
    return onCustomerAttached({ customer, address, redeemed: true });
}

async function removeCustomer() {
    attachedCustomer.value = null;
    attachedAddress.value = null;
    if (serverOrder.value) {
        try {
            serverOrder.value = await OrderingApi.updateOrder(
                serverOrder.value.id,
                {
                    customer_id: null,
                    customer_address_id: null,
                    customer_name: null,
                    customer_phone: null,
                },
                { toast: false },
            );
        } catch (e) {
            console.warn("Failed to detach customer", e);
            notify.error(e.response?.data?.message || "Could not remove that customer.");
        }
    }
    persistLocalDraft();
}

async function loadCombos() {
    if (combos.value.length || combosLoading.value) return;
    combosLoading.value = true;
    comboError.value = "";
    try {
        combos.value = (await PricingApi.combos({ active_only: 1 })).data;
    } catch (e) {
        comboError.value = "Could not load deals.";
    } finally {
        combosLoading.value = false;
    }
}
// Searching should find deals too, so typing a query fetches them even if the
// "Deals & Combos" tab was never opened.
watch(itemSearch, (q) => {
    if (q.trim() && !combos.value.length && !combosLoading.value) loadCombos();
});
async function showCombos() {
    activeCat.value = "combos";
    await loadCombos();
    if (comboError.value) showError(comboError.value);
}
/*
 * A combo is picked from the grid, under "Deals & Combos", and the dialog is
 * where its choices are made. The top bar used to carry a Combos button too,
 * which opened the same dialog with nothing chosen — a second door into a
 * screen the grid already reaches, taking up room on a bar the cashier reads
 * on every order.
 */
function onComboClick(c) {
    if (!canTakeOrders.value) return;
    comboDialog.value = { open: true, busy: false, error: "", initial: c };
}
async function addCombo(payload) {
    comboDialog.value.busy = true;
    comboDialog.value.error = "";
    try {
        if (serverOrder.value) {
            // Already a real order — the deal goes straight onto it.
            serverOrder.value = await OrderingApi.addCombo(
                serverOrder.value.id,
                payload,
                { toast: false },
            );
            rebuildCartFromServer();
            draftState.value = "saved";
        } else {
            // Uncommitted cart: price the deal without opening an order, show
            // it in the cart, and keep the choices to replay at commit time.
            await addLocalCombo(payload);
        }
        comboDialog.value.open = false;
        showToast("Combo added.");
        scheduleAutoFire();
    } catch (e) {
        const message = e.response?.data?.message || "Could not add that combo.";
        comboDialog.value.error = message;
        notify.error(message);
    } finally {
        comboDialog.value.busy = false;
    }
}

/**
 * A deal in a cart that has not been committed. The server prices it, but
 * stores nothing; the lines sit locally and the choices are replayed onto the
 * real order the moment the cashier holds, sends or charges it.
 */
async function buildLocalComboRows(payload, touchedStamp = null) {
    const lines = await PricingApi.comboPreview(payload.combo_id, {
        quantity: payload.quantity ?? 1,
        choices: payload.choices,
    });
    // Every line of one deal shares a key, so removing any of them takes the
    // whole deal — and so the replay knows which lines it owns.
    const key = lines[0]?.combo_line_key;

    // One stamp for the whole deal, so its parts stay together at the top of
    // the cart instead of interleaving with whatever else was just tapped.
    const touched = touchedStamp ?? ++cartTouch;
    return lines.map((line) => {
        const linePayload = {
            variant_id: line.variant_id,
            quantity: line.quantity,
            modifiers: [],
            combo_id: line.combo_id,
            combo_line_key: line.combo_line_key,
            unit_price_override: line.unit_price_override,
        };
        const { name, est_unit, est_addons, modifiers } = buildDisplay(linePayload);
        return {
            // An item switched off in the menu is not in variantById; the
            // server names it instead of the bare "Item".
            name: variantById.value[line.variant_id] ? name : line.part_name || name,
            est_unit,
            est_addons,
            modifiers,
            quantity: line.quantity,
            payload: linePayload,
            touched,
            // Marks the row as a deal awaiting replay. Held on the row rather
            // than the payload so it is never sent as an order line.
            localCombo: { key, ...payload },
        };
    });
}
async function addLocalCombo(payload) {
    cart.value.push(...(await buildLocalComboRows(payload)));
    queueDraftSave();
}
function rebuildCartFromServer() {
    const order = serverOrder.value;
    if (!order) return;
    cart.value = (order.items || [])
        .filter((i) => !i.is_voided && !i.fired_at)
        .map((i) => {
            const halves = (i.halves || []).map((h) => ({
                variant_id: h.variant_id,
                multiplier: Number(h.multiplier),
            }));
            const payload = {
                variant_id: i.variant_id,
                quantity: i.quantity,
                modifiers: (i.modifiers || [])
                    .filter((m) => m.modifier_id)
                    .map((m) => ({
                        modifier_id: m.modifier_id,
                        quantity: Math.max(1, m.quantity || 1),
                    })),
                ...(halves.length >= 2 ? { halves } : {}),
                ...(i.notes ? { notes: i.notes } : {}),
                ...(i.combo_id
                    ? {
                          combo_id: i.combo_id,
                          combo_line_key: i.combo_line_key,
                          unit_price_override: i.unit_price,
                      }
                    : {}),
            };
            const { name, est_unit, est_addons, modifiers } =
                buildDisplay(payload);
            return {
                // A deal part whose item is hidden from the menu is not in
                // variantById: keep the name the server stored.
                name: variantById.value[i.variant_id] ? name : i.name || name,
                est_unit,
                est_addons,
                modifiers,
                quantity: i.quantity,
                payload,
            };
        });
}
async function attachTableSession(sessionId) {
    try {
        const session = await TablesApi.session(sessionId);
        tableSession.value = session;
        orderType.value = "dine_in";
        selectTableByLabel(session.table);
        const open = (session.orders || []).find((o) => o.status === "open");
        if (open) await resumeOrder(open.id);
    } catch (e) {
        showError(e.response?.data?.message || "Could not open that table.");
    }
}
/** Returns whether the order was actually put back on the screen. */
async function resumeOrder(orderId, opts = {}) {
    try {
        const order = await OrderingApi.order(orderId);
        // Settled since it was parked — there is nothing to take back up.
        if (order.status !== "open") return false;
        serverOrder.value = order;
        fillDiscountFrom(order);
        if (order.table_session_id) {
            const seatedAt = order.table_number || order.table_label;
            tableSession.value = { id: order.table_session_id, table: seatedAt };
            orderType.value = "dine_in";
            selectTableByLabel(seatedAt);
        } else {
        orderType.value = order.order_type;
        // Resuming has to restore the dropdown, not just the label behind
        // it, or the bill looks like it has no table until one is re-picked.
        selectTableByLabel(order.table_label);
        }
        zoneId.value = order.delivery_zone_id ?? "";
        riderId.value = order.delivery?.rider_id ?? "";
        attachedCustomer.value = order.customer ?? null;
        attachedAddress.value = order.customer_address_id
            ? { id: order.customer_address_id }
            : null;
        cart.value = (order.items || [])
            .filter((i) => !i.is_voided && !i.fired_at)
            .map((i) => {
                const halves = (i.halves || []).map((h) => ({
                    variant_id: h.variant_id,
                    multiplier: Number(h.multiplier),
                }));
                const payload = {
                    variant_id: i.variant_id,
                    quantity: i.quantity,
                    modifiers: (i.modifiers || [])
                        .filter((m) => m.modifier_id)
                        .map((m) => ({
                            modifier_id: m.modifier_id,
                            quantity: Math.max(1, m.quantity || 1),
                        })),
                    ...(halves.length >= 2 ? { halves } : {}),
                    ...(i.notes ? { notes: i.notes } : {}),
                    ...(i.combo_id
                        ? {
                              combo_id: i.combo_id,
                              combo_line_key: i.combo_line_key,
                              unit_price_override: i.unit_price,
                          }
                        : {}),
                };
                const { name, est_unit, est_addons, modifiers } =
                    buildDisplay(payload);
                return {
                    name,
                    est_unit,
                    est_addons,
                    modifiers,
                    quantity: i.quantity,
                    payload,
                };
            });
        draftState.value = "saved";
        return true;
    } catch (e) {
        if (!opts.quiet)
            showError(e.response?.data?.message || "Could not load that order.");
        return false;
    }
}
</script>

<template>
    <div class="flex h-svh flex-col gap-3 overflow-hidden bg-muted/40 p-2 sm:p-3">
        <!-- Session Gate -->
        <div
            v-if="!loading && !hasSession"
            class="flex items-center justify-between gap-3 rounded-xl border border-accent/40 bg-accent/10 px-4 py-3"
        >
            <div class="flex items-center gap-2 text-sm font-medium">
                <Wallet class="size-5 shrink-0 text-accent" />
                <span>{{ drawerNotice }}</span>
            </div>
            <router-link
                v-if="canOpenDrawer"
                :to="{ name: 'pos.session' }"
                class="btn-primary !h-9 shrink-0"
                >{{ drawerAction }}</router-link
            >
        </div>

        <!-- Offline Notice -->
        <div
            v-if="!offline.online || offline.pending || offline.notice"
            class="flex items-center justify-between gap-3 rounded-xl border px-4 py-2.5 text-sm font-medium"
            :class="
                offline.online
                    ? 'border-primary/30 bg-primary/5 text-primary'
                    : 'border-accent/40 bg-accent/10 text-accent-foreground'
            "
        >
            <span class="flex items-center gap-2">
                <WifiOff v-if="!offline.online" class="size-4" /><Wifi
                    v-else
                    class="size-4"
                />
                {{
                    offline.notice ||
                    (offline.online
                        ? "Back online."
                        : "Offline — sales are queued on this device.")
                }}
            </span>
            <span v-if="offline.pending" class="badge-warning"
                >{{ offline.pending }} waiting to sync</span
            >
        </div>

        <!-- Top Navigation Bar. Two layouts share one state: a single row of
             everything on a wide desk (xl+), and a responsive stacked bar on
             phones, tablets, and narrower laptops. -->
        <nav class="relative rounded-2xl border bg-card shadow-sm">
            <!-- ===== Desk ===== -->
            <div class="hidden items-center gap-3 px-3 py-2 xl:flex">
                <router-link
                    class="grid size-9 shrink-0 place-items-center rounded-lg text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                    title="Back to dashboard"
                    :to="{ name: 'dashboard' }"
                >
                    <Home class="size-5" />
                </router-link>
                <span class="h-6 w-px shrink-0 bg-border"></span>

                <!-- What kind of order: one tap, not a dropdown. -->
                <div
                    class="flex shrink-0 items-center gap-1 rounded-xl bg-muted p-1"
                    :class="tableLocked || outWithRider ? 'opacity-60' : ''"
                    :title="tableLocked ? 'Fixed while the bill is on a table' : outWithRider ? 'Fixed while it is out with a rider' : ''"
                >
                    <button
                        v-for="o in orderTypeOptions"
                        :key="o.value"
                        type="button"
                        class="flex items-center gap-1.5 rounded-lg px-3 py-1.5 text-sm font-semibold transition-all disabled:cursor-not-allowed"
                        :class="orderType === o.value
                            ? 'bg-card text-primary shadow-sm'
                            : 'text-muted-foreground hover:text-foreground'"
                        :disabled="tableLocked || outWithRider"
                        @click="pickOrderType(o.value)"
                    >
                        <component :is="ORDER_TYPE_ICONS[o.value]" class="size-4" />
                        {{ o.label }}
                    </button>
                </div>

                <!-- Only the controls this kind of order needs, grouped into one
                     tinted strip beside the channel so they read as "the
                     details of this delivery" rather than loose boxes. Each
                     carries an icon, and the chosen zone and rider show their
                     fee and current runs in the box itself. -->
                <div
                    v-if="orderType === 'dine_in' || isDelivery"
                    class="flex min-w-0 items-center gap-1 rounded-xl bg-muted p-1 [&_.input]:h-9 [&_.input]:border-transparent [&_.input]:bg-card [&_.input]:shadow-sm"
                >
                    <SearchableSelect
                        v-if="orderType === 'dine_in'"
                        class="w-44"
                        v-model="selectedTableId"
                        :icon="Armchair"
                        :invalid="needsTable"
                        :options="tableOptions"
                        :placeholder="tablePlaceholder"
                        :disabled="tableDisabled"
                        any-label="No table"
                        :title="needsTable ? 'A dine-in order needs a table' : 'Table'"
                        @change="chooseTable"
                    />
                    <template v-if="isDelivery">
                        <!-- Where it is going decides the fee. Suggested by the
                             customer's address, changeable by hand. -->
                        <SearchableSelect
                            class="w-52"
                            v-model="zoneId"
                            :icon="MapPin"
                            show-hint
                            :invalid="!attachedAddress?.delivery_zone_id"
                            :options="zoneOptions"
                            :placeholder="zones.length ? 'Zone' : 'No zones set up'"
                            any-label="No zone"
                            :disabled="deliveryLocked"
                            :title="deliveryLocked ? 'The zone is fixed after delivery' : 'Delivery zone — sets the fee'"
                            @change="chooseZone"
                        />
                        <SearchableSelect
                            class="w-52"
                            v-model="riderId"
                            :icon="Bike"
                            show-hint
                            :options="riderOptions"
                            :placeholder="riders.length ? 'Rider' : 'No riders on duty'"
                            any-label="No rider yet"
                            :disabled="deliveryLocked"
                            :title="deliveryLocked ? 'The rider is fixed after delivery' : 'Rider'"
                            @change="chooseRider"
                        />
                        <!-- Where it is going, for a caller who is not a
                             customer. A saved customer address wins, so the
                             button steps aside once one is attached. -->
                        <button
                            v-if="!attachedAddress"
                            type="button"
                            class="flex h-9 min-w-0 max-w-[14rem] items-center gap-2 rounded-md bg-card px-3 text-sm shadow-sm transition-colors hover:text-primary"
                            :title="serverOrder?.delivery_address || 'Add the delivery address'"
                            @click="openDeliveryDetails"
                        >
                            <MapPinHouse class="size-4 shrink-0" :class="serverOrder?.delivery_address ? 'text-primary' : 'text-muted-foreground'" />
                            <span class="truncate" :class="serverOrder?.delivery_address ? 'text-foreground' : 'text-muted-foreground'">
                                {{ serverOrder?.delivery_address || 'Address' }}
                            </span>
                        </button>
                    </template>
                </div>

                <div class="ml-auto flex shrink-0 items-center gap-2">
                    <BranchSelector compact />
                    <ThemeToggle />

                    <!-- Customer: a chip with balance and remove when attached. -->
                    <div v-if="attachedCustomer" class="flex min-w-0 max-w-[20rem] items-center gap-2 rounded-lg border bg-card px-3 py-1.5 shadow-sm">
                        <button class="flex min-w-0 items-center gap-1.5 text-sm font-medium text-foreground hover:underline" @click="openCustomer">
                            <User class="size-4 shrink-0 text-primary" />
                            <span class="max-w-28 truncate font-semibold">{{ attachedCustomer.name || attachedCustomer.phone }}</span>
                        </button>
                        <span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold uppercase leading-tight tracking-wide" :class="attachedBalance.cls">
                            {{ attachedBalance.text }}
                        </span>
                        <button class="btn-ghost !h-6 !w-6 shrink-0 rounded-full !px-0 text-destructive hover:bg-destructive/10" title="Remove customer" @click="removeCustomer">
                            <X class="size-3.5" />
                        </button>
                    </div>
                    <button v-else class="btn-outline !h-9" :disabled="!canTakeOrders" @click="openCustomer">
                        <User class="size-4" /> Customer
                    </button>

                    <!-- One way in to every order: what is live right now, and
                         what has already been rung up. -->
                    <button class="btn-outline !h-9" @click="openOrders">
                        <ReceiptText class="size-4" /> Orders
                        <span v-if="openBillCount" class="tab-count ml-1">{{ openBillCount }}</span>
                    </button>
                </div>
            </div>

            <!-- ===== Phone / tablet ===== -->
            <div class="flex flex-col gap-2 p-2 xl:hidden">
                <!-- Row 1: navigation and quick actions. The order type gets its
                     own full-width row so three choices never squeeze beside
                     the branch, theme, customer, and orders controls. -->
                <div class="flex items-center gap-2">
                    <router-link class="btn-ghost !h-10 !w-10 shrink-0 !px-0" title="Back to dashboard" :to="{ name: 'dashboard' }">
                        <Home class="size-5" />
                    </router-link>
                    <button
                        class="btn-outline relative !h-10 !w-10 shrink-0 !px-0"
                        :class="attachedCustomer ? 'border-primary text-primary' : ''"
                        :disabled="!canTakeOrders"
                        :title="attachedCustomer ? attachedCustomer.name || attachedCustomer.phone : 'Customer'"
                        @click="openCustomer"
                    >
                        <User class="size-5" />
                        <span v-if="attachedCustomer" class="absolute -right-1 -top-1 size-2.5 rounded-full bg-primary ring-2 ring-card"></span>
                    </button>
                    <!-- The "more" menu held only combos, history, the kitchen
                         dropdown and a clock. With all four gone there is
                         nothing left to hide behind it. -->
                    <button class="btn-outline relative !h-10 !w-10 shrink-0 !px-0" title="Orders" @click="openOrders">
                        <ReceiptText class="size-5" />
                        <span
                            v-if="openBillCount"
                            class="absolute -right-1.5 -top-1.5 grid h-5 min-w-5 place-items-center rounded-full bg-primary px-1 text-[10px] font-bold text-primary-foreground ring-2 ring-card"
                        >{{ openBillCount }}</span>
                    </button>
                    <BranchSelector compact />
                    <ThemeToggle />
                </div>

                <!-- Order type: a full-width, three-column control on phones and
                     tablets. Labels remain visible so the action is clear even
                     when the terminal is being used without a mouse. -->
                <div
                    class="grid min-w-0 grid-cols-3 gap-1 rounded-xl bg-muted p-1"
                    :class="tableLocked || outWithRider ? 'opacity-60' : ''"
                >
                    <button
                        v-for="o in orderTypeOptions"
                        :key="o.value"
                        type="button"
                        class="flex min-w-0 items-center justify-center gap-1 rounded-lg px-1.5 py-2 text-[11px] font-semibold leading-tight transition-all disabled:cursor-not-allowed sm:gap-1.5 sm:px-2 sm:py-1.5 sm:text-xs"
                        :class="orderType === o.value
                            ? 'bg-card text-primary shadow-sm'
                            : 'text-muted-foreground'"
                        :disabled="tableLocked || outWithRider"
                        :title="o.label"
                        @click="pickOrderType(o.value)"
                    >
                        <component :is="ORDER_TYPE_ICONS[o.value]" class="size-4 shrink-0" />
                        <span class="truncate">{{ o.label }}</span>
                    </button>
                </div>

                <!-- Order details, only when the selected type needs them. -->
                <div
                    v-if="orderType === 'dine_in' || isDelivery"
                    class="grid gap-1 rounded-xl bg-muted p-1 [&_.input]:h-10 [&_.input]:border-transparent [&_.input]:bg-card [&_.input]:shadow-sm"
                    :class="isDelivery ? 'grid-cols-2' : 'grid-cols-1'"
                >
                    <SearchableSelect
                        v-if="orderType === 'dine_in'"
                        class="min-w-0"
                        v-model="selectedTableId"
                        :icon="Armchair"
                        :invalid="needsTable"
                        :options="tableOptions"
                        :placeholder="tablePlaceholder"
                        :disabled="tableDisabled"
                        any-label="No table"
                        @change="chooseTable"
                    />
                    <template v-if="isDelivery">
                        <SearchableSelect
                            class="min-w-0"
                            v-model="zoneId"
                            :icon="MapPin"
                            show-hint
                            :invalid="!attachedAddress?.delivery_zone_id"
                            :options="zoneOptions"
                            :placeholder="zones.length ? 'Zone' : 'No zones'"
                            any-label="No zone"
                            :disabled="deliveryLocked"
                            @change="chooseZone"
                        />
                        <SearchableSelect
                            class="min-w-0"
                            v-model="riderId"
                            :icon="Bike"
                            :options="riderOptions"
                            :placeholder="riders.length ? 'Rider' : 'No riders'"
                            any-label="No rider yet"
                            :disabled="deliveryLocked"
                            @change="chooseRider"
                        />
                        <button
                            v-if="!attachedAddress"
                            type="button"
                            class="col-span-2 flex h-10 min-w-0 items-center gap-2 rounded-md bg-card px-3 text-sm shadow-sm"
                            @click="openDeliveryDetails"
                        >
                            <MapPinHouse class="size-4 shrink-0" :class="serverOrder?.delivery_address ? 'text-primary' : 'text-muted-foreground'" />
                            <span class="truncate" :class="serverOrder?.delivery_address ? 'text-foreground' : 'text-muted-foreground'">
                                {{ serverOrder?.delivery_address || 'Add the delivery address' }}
                            </span>
                        </button>
                    </template>
                </div>

                <!-- Attached customer, spelled out since the button above is only an icon. -->
                <div v-if="attachedCustomer" class="flex min-w-0 max-w-full items-center gap-2 rounded-lg border bg-muted/30 px-3 py-1.5 text-sm">
                    <User class="size-4 shrink-0 text-primary" />
                    <button class="min-w-0 flex-1 truncate text-left font-semibold hover:underline" @click="openCustomer">
                        {{ attachedCustomer.name || attachedCustomer.phone }}
                    </button>
                    <span class="shrink-0 rounded-full px-2 py-0.5 text-[10px] font-bold uppercase leading-tight tracking-wide" :class="attachedBalance.cls">
                        {{ attachedBalance.text }}
                    </span>
                    <button class="btn-ghost !h-6 !w-6 shrink-0 rounded-full !px-0 text-destructive hover:bg-destructive/10" title="Remove customer" @click="removeCustomer">
                        <X class="size-3.5" />
                    </button>
                </div>
            </div>
        </nav>

        <!-- Where a delivery is going, for a caller who is not a customer. -->
        <DeliveryDetailsDialog
            :open="deliveryDetails.open"
            :order-number="serverOrder?.order_number ?? null"
            :busy="deliveryDetails.busy"
            :error="deliveryDetails.error"
            :initial="serverOrder || {}"
            @save="saveDeliveryDetails"
            @close="deliveryDetails.open = false"
        />

        <!-- Every order, live and past, behind the one Orders button. -->
        <OrdersDialog
            :open="bills.open"
            :rows="openBills"
            :loading="bills.loading"
            :current-id="serverOrder?.id ?? null"
            :can-void="auth.can('pos.history-all.void')"
            :can-void-open="auth.can('pos.register.void_order')"
            @close="bills.open = false"
            @refresh="loadOpenBills"
            @voided="onOrderVoided"
            @settle="settleFromOrders"
            @settle-and-free="settleFromOrders($event, { thenFreeTable: true })"
            @pay-delivery="settleFromOrders($event, { thenSettleRun: true })"
            @settle-delivery="settleDeliveryFromOrders"
            @close-table="closeTableFromOrders"
            @hand-over="handOverFromOrders"
            @edit="resumeBill"
        />

        <!-- Main Content Area -->
        <div
            class="flex min-h-0 flex-1 gap-4"
            :class="canTakeOrders ? '' : 'pointer-events-none opacity-50'"
        >
            <!-- Menu Section -->
            <div class="flex min-w-0 flex-1 flex-col gap-3">
                <!-- Search, categories and deals. On a desk they share one line:
                     the search on the left, the categories scrolling across the
                     middle, Deals pinned at the end. On a smaller screen the
                     categories and Deals drop to a second row. The search takes
                     "/" from anywhere on the till. -->
                <div class="flex flex-col gap-2 lg:flex-row lg:items-center">
                    <div class="relative min-w-0 lg:w-64 lg:shrink-0">
                        <Search class="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                        <input
                            ref="searchInput"
                            v-model="itemSearch"
                            type="search"
                            class="h-9 w-full rounded-lg border border-foreground/15 bg-card pl-9 pr-10 text-sm text-foreground shadow-sm outline-none transition placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20"
                            placeholder="Search the menu…"
                            @keydown.esc="itemSearch = ''"
                        />
                        <button
                            v-if="itemSearch"
                            type="button"
                            class="absolute right-1.5 top-1/2 grid size-6 -translate-y-1/2 place-items-center rounded-full text-muted-foreground transition-colors hover:bg-destructive/10 hover:text-destructive"
                            aria-label="Clear search"
                            @click="itemSearch = ''; searchInput?.focus()"
                        >
                            <X class="size-4" />
                        </button>
                        <kbd
                            v-else
                            class="pointer-events-none absolute right-2.5 top-1/2 hidden -translate-y-1/2 rounded border bg-muted px-1.5 text-[10px] font-semibold leading-4 text-muted-foreground sm:block"
                            title="Press / to search"
                        >/</kbd>
                    </div>

                    <div class="flex min-w-0 flex-1 items-center gap-2">
                        <button
                            type="button"
                            class="flex h-9 shrink-0 items-center gap-1.5 rounded-lg border px-3 text-sm font-semibold shadow-sm transition-all"
                            :class="showingCombos
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'border-primary/40 bg-card text-primary hover:bg-primary/5'"
                            :title="showingCombos ? 'Back to the menu' : 'Show the deals'"
                            @click="showingCombos ? (activeCat = 'all') : showCombos()"
                        >
                            <Layers class="size-4" /> Deals
                            <span v-if="combos.length" class="tabular-nums opacity-70">{{ combos.length }}</span>
                        </button>

                        <!-- Categories as pills, each with its item count. The
                             strip scrolls with no bar; arrows and a fade show
                             only on a side that still hides pills. -->
                        <div class="relative flex min-w-0 flex-1 items-center">
                            <div
                                ref="catStrip"
                                class="scrollbar-hide flex min-w-0 flex-1 items-center gap-1.5 overflow-x-auto scroll-smooth py-0.5"
                                @scroll.passive="measureCats"
                                @wheel="wheelCats"
                            >
                                <button
                                    v-for="c in categoryPills"
                                    :key="c.value"
                                    type="button"
                                    :data-active-cat="String(activeCat) === String(c.value)"
                                    class="flex h-9 shrink-0 items-center gap-1.5 rounded-lg border px-3 text-xs font-semibold shadow-sm transition-all"
                                    :class="String(activeCat) === String(c.value)
                                        ? 'border-primary bg-primary text-primary-foreground'
                                        : 'border-foreground/15 bg-card text-muted-foreground hover:border-primary/50 hover:text-foreground'"
                                    @click="activeCat = c.value"
                                >
                                    <LayoutGrid v-if="c.value === 'all'" class="size-3.5" />
                                    {{ c.label }}
                                    <span
                                        class="rounded px-1.5 text-[10px] font-bold leading-4 tabular-nums"
                                        :class="String(activeCat) === String(c.value) ? 'bg-white/20' : 'bg-muted'"
                                    >{{ c.count }}</span>
                                </button>
                            </div>

                            <div
                                v-if="catMore.left"
                                class="pointer-events-none absolute inset-y-0 left-0 flex w-14 items-center bg-gradient-to-r from-card via-card/90 to-transparent"
                            >
                                <button
                                    type="button"
                                    class="pointer-events-auto grid size-8 place-items-center rounded-full border border-foreground/15 bg-card text-muted-foreground shadow-md transition hover:border-primary/50 hover:text-primary"
                                    aria-label="Earlier categories"
                                    @click="scrollCats(-1)"
                                >
                                    <ChevronLeft class="size-4" />
                                </button>
                            </div>
                            <div
                                v-if="catMore.right"
                                class="pointer-events-none absolute inset-y-0 right-0 flex w-14 items-center justify-end bg-gradient-to-l from-card via-card/90 to-transparent"
                            >
                                <button
                                    type="button"
                                    class="pointer-events-auto grid size-8 place-items-center rounded-full border border-foreground/15 bg-card text-muted-foreground shadow-md transition hover:border-primary/50 hover:text-primary"
                                    aria-label="More categories"
                                    @click="scrollCats(1)"
                                >
                                    <ChevronRight class="size-4" />
                                </button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- The grid. Every tile carries a solid border, so a tile
                     reads as a button on the white card behind it rather than
                     a picture floating in space. -->
                <p v-if="loading" class="py-10 text-center text-sm text-muted-foreground">
                    <Loader2 class="mx-auto mb-2 size-5 animate-spin" /> Loading menu…
                </p>
                <div
                    v-else
                    class="app-scrollbar grid auto-rows-max content-start grid-cols-3 gap-2 overflow-y-auto p-0.5 pr-1 sm:grid-cols-4 md:grid-cols-5 lg:grid-cols-5 xl:grid-cols-6 2xl:grid-cols-8"
                >
                    <button
                        v-for="it in visibleItems"
                        :key="it.id"
                        type="button"
                        :style="{ borderRadius: '14px' }"
                        class="group flex flex-col overflow-hidden border-2 border-foreground/15 bg-card text-left shadow-sm transition-all hover:-translate-y-0.5 hover:border-primary hover:shadow-md active:scale-[0.97]"
                        :class="!it.is_available ? 'pointer-events-none opacity-50 grayscale' : ''"
                        @click="onItemClick(it)"
                    >
                        <span class="block p-1 pb-0">
                            <span
                                :style="{ borderRadius: '10px', overflow: 'hidden' }"
                                class="relative block aspect-[4/3] w-full bg-muted"
                            >
                                <img
                                    v-if="it.image_url"
                                    :src="it.image_url"
                                    alt=""
                                    loading="lazy"
                                    class="size-full object-cover transition duration-300 group-hover:scale-105"
                                />
                                <span v-else class="grid size-full place-items-center bg-gradient-to-br from-muted to-muted/40 text-muted-foreground/40">
                                    <UtensilsCrossed class="size-6" />
                                </span>
                                <span
                                    v-if="it.allows_half_and_half"
                                    class="absolute left-1 top-1 rounded-md bg-black/70 px-1.5 py-px text-[9px] font-bold text-white backdrop-blur-sm"
                                >½ &amp; ½</span>
                                <span
                                    v-if="!it.is_available"
                                    class="absolute inset-x-0 bottom-0 bg-black/70 py-0.5 text-center text-[9px] font-bold uppercase tracking-wide text-white"
                                >Sold out</span>
                            </span>
                        </span>
                        <span class="flex flex-1 flex-col justify-between gap-1 px-2 pb-2 pt-1.5">
                            <span class="line-clamp-2 text-xs font-semibold leading-tight text-foreground">{{ it.name }}</span>
                            <span class="text-[13px] font-bold tabular-nums text-primary">{{ format(it.variants[0]?.price ?? 0) }}</span>
                        </span>
                    </button>

                    <!-- Deals: the whole list on the Deals tab, or the ones that
                         match a search on any other. One tile, not two copies. -->
                    <button
                        v-for="c in gridCombos"
                        :key="'combo' + c.id"
                        type="button"
                        :style="{ borderRadius: '14px' }"
                        class="group flex flex-col overflow-hidden border-2 border-primary/30 bg-card text-left shadow-sm transition-all hover:-translate-y-0.5 hover:border-primary hover:shadow-md active:scale-[0.97]"
                        @click="onComboClick(c)"
                    >
                        <span class="block p-1 pb-0">
                            <span
                                :style="{ borderRadius: '10px', overflow: 'hidden' }"
                                class="relative block aspect-[4/3] w-full bg-muted"
                            >
                                <img
                                    v-if="c.image_url"
                                    :src="c.image_url"
                                    alt=""
                                    loading="lazy"
                                    class="size-full object-cover transition duration-300 group-hover:scale-105"
                                />
                                <span v-else class="grid size-full place-items-center bg-gradient-to-br from-primary/10 to-primary/5 text-primary/40">
                                    <Layers class="size-6" />
                                </span>
                                <span class="absolute left-1 top-1 rounded-md bg-primary px-1.5 py-px text-[9px] font-bold uppercase text-primary-foreground">Deal</span>
                            </span>
                        </span>
                        <span class="flex flex-1 flex-col justify-between gap-1 px-2 pb-2 pt-1.5">
                            <span class="line-clamp-2 text-xs font-semibold leading-tight text-foreground">{{ c.name }}</span>
                            <span class="flex items-baseline justify-between gap-1">
                                <span class="text-[13px] font-bold tabular-nums text-primary">{{ format(c.price) }}</span>
                                <span class="shrink-0 text-[10px] font-medium text-muted-foreground">{{ c.slots.length }} parts</span>
                            </span>
                        </span>
                    </button>

                    <p v-if="showingCombos && combosLoading" class="col-span-full py-10 text-center text-sm text-muted-foreground">
                        <Loader2 class="mx-auto mb-2 size-5 animate-spin" /> Loading deals…
                    </p>
                    <div
                        v-else-if="!visibleItems.length && !gridCombos.length"
                        class="col-span-full flex flex-col items-center justify-center py-14 text-center text-muted-foreground"
                    >
                        <Search class="mb-2 size-8 text-muted-foreground/40" />
                        <p class="text-sm font-semibold text-foreground">Nothing matches</p>
                        <p class="text-xs">
                            <template v-if="itemSearch">Try another word, or </template>
                            <button v-if="itemSearch" type="button" class="font-semibold text-primary hover:underline" @click="itemSearch = ''">clear the search</button>
                            <template v-else>This category is empty.</template>
                        </p>
                    </div>
                </div>
            </div>

            <!-- Cart Section: a sheet over the menu on phones, a column from lg up -->
            <div
                class="fixed inset-0 z-40 flex-col bg-card lg:static lg:z-auto lg:flex lg:h-full lg:w-[24rem] lg:shrink-0 lg:overflow-hidden lg:rounded-2xl lg:border lg:shadow-sm xl:w-[26rem]"
                :class="cartOpen ? 'flex' : 'hidden'"
            >
                <div class="flex items-center justify-between border-b px-3 py-2 lg:hidden">
                    <span class="text-sm font-semibold">Current order</span>
                    <button class="btn-ghost !h-8 !w-8 !px-0" aria-label="Back to menu" @click="cartOpen = false"><X class="size-4" /></button>
                </div>
                <!-- Header: one line — which order, what kind, where it has got
                     to, and whether it is saved. It used to take two rows, and
                     every row up here is a row the item list does not get. -->
                <div class="flex items-center gap-2 border-b bg-muted/30 px-3 py-2 text-[11px] font-semibold">
                    <span class="shrink-0 rounded-md bg-primary/10 px-2 py-0.5 text-xs font-bold tabular-nums text-primary">
                        #{{ serverOrder?.order_number || "New" }}
                    </span>
                    <span class="min-w-0 truncate text-xs font-medium text-muted-foreground">
                        {{ orderTypeOptions.find((type) => type.value === orderType)?.label }}<template v-if="tableLabel"> · {{ tableLabel }}</template>
                    </span>
                    <span
                        v-if="serverOrder?.delivery?.rider"
                        class="shrink-0 truncate rounded-full bg-accent/15 px-2 py-0.5 uppercase tracking-wide text-accent-foreground"
                        :title="`Out with ${serverOrder.delivery.rider}`"
                    >On the road</span>
                    <span
                        v-else-if="isConfirmed"
                        class="shrink-0 rounded-full bg-primary/10 px-2 py-0.5 uppercase tracking-wide text-primary"
                    >In kitchen</span>

                    <span class="ml-auto flex shrink-0 items-center gap-1">
                        <!-- Hold: park this order and serve the next guest. The
                             one order action left up here, so it sits in the
                             header rather than taking a whole strip of its own. -->
                        <button
                            class="flex h-7 items-center gap-1 rounded-md bg-sky-500/10 px-2 text-[11px] font-semibold text-sky-700 transition-colors hover:bg-sky-500/20 disabled:pointer-events-none disabled:opacity-40 dark:text-sky-400"
                            :disabled="(!cart.length && !serverOrder) || holding"
                            title="Park this order and serve the next guest"
                            @click="holdOrder"
                        >
                            <Loader2 v-if="holding" class="size-3.5 animate-spin" /><Pause v-else class="size-3.5" />
                            Hold
                        </button>
                        <!-- Autosave state: every edit is written to the draft
                             order, so this is the cashier's proof it landed. -->
                        <button
                            v-if="draftBadge"
                            class="flex items-center gap-1 rounded-full px-1.5 py-0.5 transition-colors"
                            :class="[
                                draftBadge.cls,
                                draftState === 'error'
                                    ? 'bg-destructive/10 hover:bg-destructive/20'
                                    : '',
                            ]"
                            :title="
                                draftState === 'error'
                                    ? 'Saving failed — tap to try again'
                                    : draftState === 'local'
                                      ? 'Kept on this device. Hold it or send it to the kitchen to put it on the books.'
                                      : 'This order is saved on the server'
                            "
                            :disabled="draftState !== 'error'"
                            @click="retryDraftSave"
                        >
                            <Loader2
                                v-if="draftState === 'saving'"
                                class="size-3 animate-spin"
                            />
                            <CloudOff
                                v-else-if="draftState === 'error'"
                                class="size-3"
                            />
                            <Check
                                v-else-if="draftState === 'saved'"
                                class="size-3"
                            />
                            <Laptop
                                v-else-if="draftState === 'local'"
                                class="size-3"
                            />
                            <span
                                v-else
                                class="size-1.5 rounded-full bg-current"
                            ></span>
                            {{ draftBadge.text }}
                        </button>
                        <button
                            class="grid size-7 shrink-0 place-items-center rounded-md text-destructive transition-colors hover:bg-destructive/10 disabled:pointer-events-none disabled:opacity-30"
                            :title="cart.length ? 'Clear cart' : 'Start a new order'"
                            :disabled="!cart.length && !serverOrder"
                            @click="clearCart"
                        >
                            <RotateCcw class="size-3.5" />
                        </button>
                    </span>
                </div>

                <!-- Cart Items. One line per item — name, quantity, price and
                     remove side by side — newest at the top, where the eye
                     lands after a tap. Add-ons ride along under the name. -->
                <div class="app-scrollbar flex-1 space-y-1.5 overflow-y-auto p-2.5">
                    <div
                        v-if="!cart.length && !hasFired"
                        class="flex flex-col items-center justify-center py-16 text-center text-muted-foreground"
                    >
                        <UtensilsCrossed
                            class="mb-3 size-10 text-muted-foreground/30"
                        />
                        <span class="text-sm font-semibold"
                            >Your order is empty</span
                        >
                        <span class="text-xs"
                            >Tap items from the menu to add them.</span
                        >
                    </div>
                    <p
                        v-else-if="!cart.length"
                        class="py-3 text-center text-xs text-muted-foreground"
                    >
                        Add more items for the next round, or take payment.
                    </p>

                    <!-- Pending lines first: they are the ones still being
                         worked on, and the ones a tap just changed. -->
                    <div
                        v-for="{ row, i } in cartView"
                        :key="'c' + i"
                        class="flex items-center gap-2 rounded-lg border border-foreground/10 bg-background px-2.5 py-1.5 transition-colors hover:border-primary/50"
                    >
                        <div class="min-w-0 flex-1" :title="`${row.name} — ${format(row.est_unit)} each`">
                            <p class="truncate text-[13px] font-semibold leading-tight text-foreground">{{ row.name }}</p>
                            <p v-if="row.payload?.combo_id" class="text-[10px] font-bold uppercase leading-tight text-primary">Deal</p>
                            <p v-if="row.modifiers?.length" class="truncate text-[10px] leading-tight text-muted-foreground">
                                <template v-for="(m, mi) in row.modifiers" :key="mi">{{ mi ? ", " : "+ " }}{{ m.quantity > 1 ? m.quantity + "× " : "" }}{{ m.name }}</template>
                            </p>
                        </div>

                        <div
                            v-if="row.payload?.combo_id && row.localCombo && isFirstDealRow(i)"
                            class="flex shrink-0 items-center overflow-hidden rounded-md border border-input bg-background"
                        >
                            <button
                                class="grid size-6 place-items-center border-r border-input text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                :aria-label="`One fewer ${row.name} deal`"
                                @click="changeComboQty(i, -1)"
                            ><Minus class="size-3" /></button>
                            <NumberInput
                                :model-value="row.localCombo.quantity ?? 1"
                                class="h-6 w-9 border-0 border-x border-input bg-transparent px-0 text-[11px] font-bold shadow-none focus:border-transparent focus:outline-none focus:ring-0"
                                plain
                                align="center"
                                step="1"
                                min="1"
                                max="99"
                                :aria-label="`Quantity for ${row.name} deal`"
                                @change="handleComboQuantityInput(i, $event)"
                            />
                            <button
                                class="grid size-6 place-items-center border-l border-input text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                :aria-label="`One more ${row.name} deal`"
                                @click="changeComboQty(i, 1)"
                            ><Plus class="size-3" /></button>
                        </div>
                        <span
                            v-else-if="row.payload?.combo_id"
                            class="shrink-0 rounded-full bg-primary/10 px-2 py-0.5 text-[10px] font-bold text-primary"
                        >×{{ row.quantity }}</span>
                        <div v-else class="flex shrink-0 items-center overflow-hidden rounded-md border border-input bg-background">
                            <button
                                class="grid size-6 place-items-center border-r border-input text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                :aria-label="`One fewer ${row.name}`"
                                @click="changeQty(i, -1)"
                            ><Minus class="size-3" /></button>
                            <NumberInput
                                data-qty-input
                                :model-value="row.quantity"
                                class="h-6 w-9 border-0 border-x border-input bg-transparent px-0 text-[11px] font-bold shadow-none focus:border-transparent focus:outline-none focus:ring-0"
                                plain
                                align="center"
                                step="1"
                                min="1"
                                :max="MAX_LINE_QUANTITY"
                                :aria-label="`Quantity for ${row.name}`"
                                @change="handleQuantityInput(i, $event)"
                            />
                            <button
                                class="grid size-6 place-items-center border-l border-input text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                :aria-label="`One more ${row.name}`"
                                @click="changeQty(i, 1)"
                            ><Plus class="size-3" /></button>
                        </div>

                        <span class="w-[4.5rem] shrink-0 text-right text-xs font-bold tabular-nums">{{ format(rowTotal(row)) }}</span>

                        <button
                            class="grid size-7 shrink-0 place-items-center rounded-md text-destructive/70 transition-colors hover:bg-destructive/10 hover:text-destructive"
                            title="Remove this line"
                            @click="removeLine(i)"
                        ><Trash2 class="size-3.5" /></button>
                    </div>

                    <!-- What the kitchen already has, latest round first, in the
                         same one-line shape but quieter — it can no longer be
                         changed from here. -->
                    <div v-if="hasFired" :class="cart.length ? 'pt-2' : ''">
                        <div class="mb-1 flex items-center gap-1.5 px-1 text-[10px] font-bold uppercase tracking-wide text-muted-foreground">
                            <ChefHat class="size-3" /> With the kitchen
                        </div>
                        <div class="space-y-1">
                            <div
                                v-for="line in [...firedLines].reverse()"
                                :key="'f' + line.id"
                                class="flex items-center gap-2 rounded-lg border border-dashed bg-muted/40 px-2.5 py-1.5"
                            >
                                <div class="min-w-0 flex-1">
                                    <p class="truncate text-[13px] font-medium leading-tight text-muted-foreground">{{ line.name }}</p>
                                    <p v-if="line.modifiers?.length" class="truncate text-[10px] leading-tight text-muted-foreground">
                                        <template v-for="(m, mi) in line.modifiers" :key="m.id">{{ mi ? ", " : "+ " }}{{ m.quantity > 1 ? m.quantity + "× " : "" }}{{ m.name }}</template>
                                    </p>
                                </div>
                                <span class="shrink-0 text-xs font-semibold tabular-nums text-muted-foreground">×{{ line.quantity }}</span>
                                <span class="badge shrink-0 !text-[9px]">R{{ line.fired_round || 1 }}</span>
                                <span class="w-[4.5rem] shrink-0 text-right text-xs font-semibold tabular-nums text-muted-foreground">{{ format(line.line_total) }}</span>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="border-t bg-muted/20 p-3">
                    <div class="space-y-1 text-xs">
                        <div class="flex justify-between text-muted-foreground">
                            <span>Subtotal</span
                            ><span class="font-medium">{{
                                format(displaySubtotal)
                            }}</span>
                        </div>
                        <!-- Discount, right under the subtotal it comes off:
                             Rs or %, the figure, apply. The reason is still
                             asked for on apply — it is what makes the
                             discount report worth reading. -->
                        <!-- Same shape as the Subtotal row above it: the label on
                             the left, the field on the right where the figure
                             would sit. What it comes to in rupees shows beside
                             the label once there is a discount. -->
                        <div v-if="canDiscount" class="flex items-center justify-between gap-2 py-0.5 text-muted-foreground">
                            <span class="flex min-w-0 items-baseline gap-1.5">
                                Discount
                                <span v-if="displayDiscount" class="truncate font-medium tabular-nums text-emerald-600">−{{ format(displayDiscount) }}</span>
                            </span>
                            <div class="flex shrink-0 items-center gap-1.5">
                            <div class="flex shrink-0 rounded-md bg-muted p-0.5">
                                <button
                                    v-for="t in [{ v: 'amount', l: 'Rs' }, { v: 'percent', l: '%' }]"
                                    :key="t.v"
                                    type="button"
                                    class="h-6 rounded px-1.5 text-[11px] font-semibold transition-colors"
                                    :class="inlineDiscount.type === t.v ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground'"
                                    @click="inlineDiscount.type = t.v"
                                >{{ t.l }}</button>
                            </div>
                            <NumberInput
                                v-model="inlineDiscount.value"
                                min="0"
                                :max="inlineDiscount.type === 'percent' ? 100 : undefined"
                                :step="inlineDiscount.type === 'percent' ? 1 : 0.01"
                                plain
                                align="left"
                                class="h-7 w-16 min-w-0 rounded-md border bg-card px-2 text-xs font-semibold text-foreground outline-none transition-colors placeholder:text-muted-foreground/40 focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary/20"
                                :class="discountMessage ? 'border-destructive' : 'border-foreground/15'"
                                placeholder="0"
                                :disabled="!cart.length && !serverOrder"
                            />
                            </div>
                        </div>
                        <div v-else-if="displayDiscount" class="flex justify-between text-muted-foreground">
                            <span>Discount</span>
                            <span class="font-medium tabular-nums text-emerald-600">−{{ format(displayDiscount) }}</span>
                        </div>
                        <p v-if="canDiscount && discountMessage" class="text-right text-[11px] font-medium text-destructive">{{ discountMessage }}</p>
                        <div
                            v-if="displayTaxExclusive"
                            class="flex justify-between text-muted-foreground"
                        >
                            <span>Tax</span
                            ><span class="font-medium"
                                >+{{ format(displayTaxExclusive) }}</span
                            >
                        </div>
                        <div
                            v-if="displayTaxInclusive"
                            class="flex justify-between text-muted-foreground"
                        >
                            <span>Tax (included)</span
                            ><span class="font-medium">{{
                                format(displayTaxInclusive)
                            }}</span>
                        </div>
                        <div
                            v-if="deliveryFee"
                            class="flex justify-between text-muted-foreground"
                        >
                            <span>Delivery<template v-if="deliveryZone"> · {{ deliveryZone }}</template></span
                            ><span class="font-medium">+{{ format(deliveryFee) }}</span>
                        </div>
                        <div
                            v-if="serverOrder?.rounding_adjustment"
                            class="flex justify-between text-muted-foreground"
                        >
                            <span>Rounding</span
                            ><span class="font-medium">{{
                                format(serverOrder.rounding_adjustment)
                            }}</span>
                        </div>
                        <!-- 1. Original Grand Total -->
                        <div
                            class="flex justify-between border-t pt-1.5 text-sm font-bold"
                        >
                            <span>Order Total</span>
                            <span class="text-primary">{{
                                format(displayTotal)
                            }}</span>
                        </div>

                        <!-- 2. Amount Already Paid (Shows only if splits/partial payments exist) -->
                        <div
                            v-if="displayPaid > 0"
                            class="flex justify-between text-emerald-600 dark:text-emerald-400 font-semibold pt-1.5 text-xs"
                        >
                            <span class="flex items-center gap-1">
                                <CheckCircle2 class="size-3.5" /> Already Paid
                            </span>
                            <span>− {{ format(displayPaid) }}</span>
                        </div>

                        <!-- 3. Final Balance Due (Shows only if splits/partial payments exist) -->
                        <div
                            v-if="displayPaid > 0"
                            class="flex justify-between border-t border-dashed pt-2 mt-1 text-base font-bold"
                        >
                            <span>Balance Due</span>
                            <span class="text-destructive">{{
                                format(displayDue)
                            }}</span>
                        </div>
                    </div>
                    <p
                        v-if="error"
                        class="mt-1.5 text-[10px] font-medium text-destructive"
                    >
                        {{ error }}
                    </p>

                    <!-- Out with a rider: where it stands, above the buttons. -->
                    <div
                        v-if="isDelivery && outWithRider"
                        class="mt-3 flex items-center gap-2 rounded-lg border border-accent/30 bg-accent/10 px-3 py-2 text-xs font-medium text-accent-foreground"
                    >
                        <Bike class="size-4 shrink-0" />
                        <span class="min-w-0 flex-1 truncate">
                            Out with {{ serverOrder.delivery.rider }}<template v-if="serverOrder.delivery.cod_amount"> · {{ format(serverOrder.delivery.cod_amount) }} to collect</template>
                        </span>
                    </div>

                    <!-- The next step and the charge, side by side: two tall
                         buttons stacked used to cost the item list a row of
                         height on every order. Charge is always the wider. -->
                    <div class="mt-3 flex gap-2">
                        <button
                            v-if="isDelivery && !outWithRider"
                            class="btn-accent !h-11 min-w-0 flex-1 text-sm font-semibold"
                            :disabled="(!cart.length && !hasFired) || !riderId || sendingOut || syncing"
                            :title="riderId ? 'Fire the kitchen, hand the order to the rider and keep the bill open for cash on delivery' : 'Choose a rider in the top bar first'"
                            @click="sendWithRider"
                        >
                            <Loader2 v-if="sendingOut" class="size-4 shrink-0 animate-spin" /><Bike v-else class="size-4 shrink-0" />
                            <span class="truncate">{{ riderId ? `Send with ${riderOptions.find((r) => String(r.value) === String(riderId))?.label || 'rider'}` : 'Send with rider' }}</span>
                        </button>
                        <button
                            v-if="orderType === 'dine_in'"
                            class="btn-outline !h-11 min-w-0 flex-1 text-sm font-semibold"
                            :disabled="!cart.length || syncing || confirming"
                            @click="sendToKitchen"
                        >
                            <Loader2 v-if="confirming" class="size-4 shrink-0 animate-spin" /><ChefHat v-else class="size-4 shrink-0" />
                            <span class="truncate">{{ cart.length ? (hasFired ? "Next round" : "Send to kitchen") : "Sent" }}</span>
                        </button>
                        <button
                            v-if="canTakePayment"
                            class="btn-primary !h-11 min-w-0 flex-[1.4] text-sm font-bold shadow-lg shadow-primary/20"
                            :disabled="(!cart.length && !hasFired) || syncing || displayDue === 0 || !hasSession"
                            :title="hasSession ? '' : 'Someone with an open cash drawer takes the payment'"
                            @click="openPay"
                        >
                            <Loader2 v-if="syncing" class="size-4 shrink-0 animate-spin" /><CreditCard v-else class="size-4 shrink-0" />
                            <span class="truncate">Charge {{ format(displayDue) }}</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>

        <!-- Phone: the way into the cart sheet -->
        <button
            v-if="!cartOpen && canTakeOrders"
            class="btn-primary fixed bottom-4 right-4 z-30 !h-12 gap-2 rounded-full !px-5 shadow-lg lg:hidden"
            @click="cartOpen = true"
        >
            <ShoppingCart class="size-5" />
            <span class="font-semibold">{{ cartCount }}</span>
            <span class="tabular-nums">{{ format(displayTotal) }}</span>
        </button>

        <!-- Dialogs -->
        <ItemDialog
            :open="itemDialog.open"
            :item="itemDialog.item"
            :variant-index="variantIndex"
            @add="addLine"
            @close="itemDialog.open = false"
        />

        <!-- Using v-if to guarantee the input value resets correctly on open -->
        <PaymentDialog
            v-if="payDialog.open"
            :open="payDialog.open"
            :total="displayDue"
            :methods="methods"
            :customer="attachedCustomer"
            :cod-rider="isDelivery && riderId ? (riderOptions.find((r) => String(r.value) === String(riderId))?.label || 'the rider') : ''"
            v-model:print-receipt="printReceiptOn"
            :busy="payDialog.busy"
            :error="payDialog.error"
            @pay="onPay"
            @close="payDialog.open = false; freeTableAfterPay = null; settleRunAfterPay = null"
            @attach-customer="attachFromPayment"
            @remove-customer="removeCustomer"
        />

        <ComboDialog
            :open="comboDialog.open"
            :combos="combos"
            :initial="comboDialog.initial"
            :busy="comboDialog.busy"
            :error="comboDialog.error"
            @add="addCombo"
            @close="comboDialog.open = false"
        />
        <CustomerDialog
            :open="customerDialog.open"
            :order-id="serverOrder?.id ?? null"
            :order-type="orderType"
            @attach="onCustomerAttached"
            @close="customerDialog.open = false"
        />

        <!-- Switching to another bill with a cart on screen -->
        <PosDialog
            :open="switchDialog.open"
            :title="`Open order #${switchDialog.bill?.order_number ?? ''}?`"
            :icon="ReceiptText"
            size="md"
            :busy="switchDialog.busy"
            @close="switchDialog.open = false"
        >
            <template #subtitle>
                The cart holds {{ cart.length }} line(s) · {{ format(estSubtotal) }}
            </template>

            <p class="text-sm text-muted-foreground">
                What is on screen lives on this device only. Choose what happens to it.
            </p>
            <div class="mt-4 space-y-2">
                <button
                    class="flex w-full items-start gap-3 rounded-xl border-2 p-3 text-left transition-colors hover:border-primary hover:bg-primary/5 disabled:pointer-events-none disabled:opacity-50"
                    :disabled="switchDialog.busy"
                    @click="switchToBill('hold')"
                >
                    <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-primary/10 text-primary"><Pause class="size-4" /></span>
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold">Keep it as a draft</span>
                        <span class="block text-xs text-muted-foreground">Every line kept. It waits under Orders to come back to.</span>
                    </span>
                </button>
                <button
                    class="flex w-full items-start gap-3 rounded-xl border-2 p-3 text-left transition-colors hover:border-destructive hover:bg-destructive/5 disabled:pointer-events-none disabled:opacity-50"
                    :disabled="switchDialog.busy"
                    @click="switchToBill('clear')"
                >
                    <span class="grid size-9 shrink-0 place-items-center rounded-lg bg-destructive/10 text-destructive"><Trash2 class="size-4" /></span>
                    <span class="min-w-0">
                        <span class="block text-sm font-semibold">Clear the cart</span>
                        <span class="block text-xs text-muted-foreground">Drops the unsent lines. Anything with the kitchen stays on the bill.</span>
                    </span>
                </button>
            </div>
            <p v-if="switchDialog.error" class="mt-3 rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2 text-sm text-destructive">
                {{ switchDialog.error }}
            </p>

            <template #footer>
                <div class="flex items-center justify-end gap-3">
                    <Loader2 v-if="switchDialog.busy" class="size-4 animate-spin text-muted-foreground" />
                    <button class="btn-ghost" :disabled="switchDialog.busy" @click="switchDialog.open = false">Stay here</button>
                </div>
            </template>
        </PosDialog>


    </div>
</template>
