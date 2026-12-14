<script setup>
import { computed, onMounted, ref } from "vue";
import { DeliveryApi } from "@/lib/customers";
import { useMoney } from "@/composables/useMoney";
import DataTable from "@/components/DataTable.vue";
import NumberInput from "@/components/NumberInput.vue";
import FilterBar from "@/components/FilterBar.vue";
import KpiCard from "@/components/KpiCard.vue";
import KpiGrid from "@/components/KpiGrid.vue";
import RowActions from "@/components/RowActions.vue";
import SearchableSelect from "@/components/SearchableSelect.vue";
import { Bike, Eye, MapPin, Plus, Pencil, Power, Trash2, Wallet } from "lucide-vue-next";

const { format } = useMoney();
const zones = ref([]),
    riders = ref([]),
    employees = ref([]),
    loading = ref(true),
    busy = ref(false),
    error = ref("");
const tab = ref("zones");
const filters = ref({ q: "", active: "" });
const filterFields = [
    { key: "q", type: "search", placeholder: "Search…" },
    {
        key: "active",
        type: "select",
        label: "Status",
        any: "All statuses",
        options: [
            { value: "1", label: "Active" },
            { value: "0", label: "Inactive" },
        ],
    },
];
const zoneColumns = [
    { key: "name", label: "Zone", sortable: true },
    { key: "branch", label: "Branch", sortable: true },
    { key: "code", label: "Code", sortable: true },
    { key: "delivery_fee", label: "Fee", numeric: true, sortable: true },
    { key: "eta_minutes", label: "Estimated Time", numeric: true },
    { key: "is_active", label: "Status" },
];
const riderColumns = [
    { key: "rider", label: "Employee / Rider", sortable: true },
    { key: "branch", label: "Branch", sortable: true },
    { key: "phone", label: "Phone" },
    { key: "vehicle", label: "Vehicle" },
    { key: "orders_out", label: "On the road", numeric: true, sortable: true },
    { key: "cash_collected", label: "Cash with rider", numeric: true, sortable: true },
    { key: "is_active", label: "Status" },
];

const vehicleOptions = [
    { value: "bike", label: "Bike" },
    { value: "bicycle", label: "Bicycle" },
    { value: "scooter", label: "Scooter" },
    { value: "car", label: "Car" },
    { value: "van", label: "Van" },
    { value: "pickup", label: "Pickup truck" },
    { value: "other", label: "Other" },
];

async function load() {
    loading.value = true;
    error.value = "";
    try {
        [zones.value, riders.value, employees.value] = await Promise.all([
            DeliveryApi.zones(),
            DeliveryApi.riders(),
            DeliveryApi.riderEmployees(),
        ]);
    } catch (e) {
        error.value =
            e.response?.data?.message || "Could not load delivery setup.";
    } finally {
        loading.value = false;
    }
}
onMounted(load);
const matches = (row, fields) =>
    !filters.value.q ||
    fields.some((v) =>
        String(v ?? "")
            .toLowerCase()
            .includes(filters.value.q.toLowerCase()),
    );
const active = (row) =>
    !filters.value.active ||
    String(Number(row.is_active)) === filters.value.active;
const displayedZones = computed(() =>
    zones.value.filter((z) => active(z) && matches(z, [z.name, z.code])),
);
const displayedRiders = computed(() =>
    riders.value.filter(
        (r) =>
            active(r) &&
            matches(r, [r.employee?.name, r.rider, r.phone, r.vehicle_label]),
    ),
);

const zoneForm = ref({ open: false, id: null, data: {} });
function openZone(zone = null) {
    zoneForm.value = {
        open: true,
        id: zone?.id ?? null,
        data: zone
            ? { ...zone, delivery_fee_rs: zone.delivery_fee / 100 }
            : {
                  name: "",
                  delivery_fee_rs: 0,
                  eta_minutes: 45,
                  is_active: true,
              },
    };
}
async function saveZone() {
    busy.value = true;
    try {
        const d = zoneForm.value.data;
        const data = {
            name: d.name,
            delivery_fee: Math.round(Number(d.delivery_fee_rs || 0) * 100),
            eta_minutes: Number(d.eta_minutes) || 45,
            is_active: !!d.is_active,
        };
        zoneForm.value.id
            ? await DeliveryApi.updateZone(zoneForm.value.id, data)
            : await DeliveryApi.createZone(data);
        zoneForm.value.open = false;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || "Could not save the zone.";
    } finally {
        busy.value = false;
    }
}
async function toggleZone(zone) {
    busy.value = true;
    try {
        await DeliveryApi.updateZone(zone.id, {
            name: zone.name,
            delivery_fee: zone.delivery_fee,
            eta_minutes: zone.eta_minutes,
            is_active: !zone.is_active,
        });
        await load();
    } catch (e) {
        error.value =
            e.response?.data?.message ||
            `Could not ${zone.is_active ? "deactivate" : "activate"} the zone.`;
    } finally {
        busy.value = false;
    }
}

const deletingZone = ref(null);
async function confirmDeleteZone() {
    busy.value = true;
    error.value = "";
    try {
        await DeliveryApi.deleteZone(deletingZone.value.id);
        deletingZone.value = null;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || "Could not delete the zone.";
        deletingZone.value = null;
    } finally {
        busy.value = false;
    }
}

const riderForm = ref({ open: false, id: null, data: {} });
function openRider(rider = null) {
    riderForm.value = {
        open: true,
        id: rider?.rider_id ?? null,
        data: rider
            ? {
                  employee_id: rider.employee_id || "",
                  vehicle: rider.vehicle || "other",
                  is_active: rider.is_active,
              }
            : { employee_id: "", vehicle: "bike", is_active: true },
    };
}
async function saveRider() {
    busy.value = true;
    try {
        riderForm.value.id
            ? await DeliveryApi.updateRider(
                  riderForm.value.id,
                  riderForm.value.data,
              )
            : await DeliveryApi.createRider(riderForm.value.data);
        riderForm.value.open = false;
        await load();
    } catch (e) {
        error.value = e.response?.data?.message || "Could not save the rider.";
    } finally {
        busy.value = false;
    }
}

const riderEmployeeOptions = computed(() => {
    const taken = new Set(
        riders.value
            .filter((r) => r.rider_id !== riderForm.value.id)
            .map((r) => String(r.employee_id)),
    );

    return employees.value
        .filter((employee) => !taken.has(String(employee.id)))
        .map((employee) => ({ value: employee.id, label: employee.name }));
});

const selectedEmployee = computed(() =>
    employees.value.find(
        (employee) =>
            String(employee.id) === String(riderForm.value.data.employee_id),
    ),
);
</script>

<template>
    <div class="space-y-6">
        <div
            class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"
        >
            <div>
                <h1 class="text-2xl font-semibold tracking-tight">
                    Zones &amp; riders
                </h1>
                <p class="text-sm text-muted-foreground">
                    Set delivery coverage, fees, riders and their current cash
                    position.
                </p>
            </div>
            <div class="flex flex-wrap gap-2 sm:justify-end">
                <button
                    v-if="tab === 'zones'"
                    class="btn-primary"
                    @click="openZone()"
                >
                    <Plus class="size-4" /> New zone</button
                ><button v-else class="btn-primary" @click="openRider()">
                    <Plus class="size-4" /> New rider
                </button>
            </div>
        </div>
        <p
            v-if="error"
            class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-2.5 text-sm text-destructive"
        >
            {{ error }}
        </p>
        <KpiGrid>
            <KpiCard
                label="Active zones"
                :value="zones.filter((z) => z.is_active).length"
                sub="Available for delivery"
                :icon="MapPin"
                :loading="loading"
            />
            <KpiCard
                label="Active riders"
                :value="riders.filter((r) => r.is_active).length"
                sub="Available to dispatch"
                :icon="Bike"
                tone="success"
                :loading="loading"
            />
            <KpiCard
                label="Orders out"
                :value="
                    riders.reduce((total, rider) => total + rider.orders_out, 0)
                "
                sub="Across all riders"
                :icon="Bike"
                tone="warning"
                :loading="loading"
            />
            <KpiCard
                label="Cash with riders"
                :value="
                    riders.reduce(
                        (total, rider) => total + rider.cash_collected,
                        0,
                    )
                "
                money
                sub="On the road or awaiting settlement"
                :icon="Wallet"
                tone="warning"
                emphasise
                :loading="loading"
            />
        </KpiGrid>
        <div class="flex flex-wrap items-center gap-1 border-b">
            <button
                class="tab"
                :class="tab === 'zones' ? 'tab-active' : ''"
                @click="tab = 'zones'"
            >
                Zones <span class="tab-count">{{ zones.length }}</span>
            </button>
            <button
                class="tab"
                :class="tab === 'riders' ? 'tab-active' : ''"
                @click="tab = 'riders'"
            >
                Riders <span class="tab-count">{{ riders.length }}</span>
            </button>
        </div>
        <FilterBar
            v-model="filters"
            :fields="filterFields"
            @change="() => {}"
        />
        <DataTable
            v-if="tab === 'zones'"
            :columns="zoneColumns"
            :rows="displayedZones"
            :loading="loading"
            actions
            item-label="zones"
            empty="No delivery zones match these filters."
        >
            <template #cell-name="{ row }"
                ><span class="font-medium text-foreground">{{
                    row.name
                }}</span></template
            ><template #cell-branch="{ row }"
                ><span class="text-muted-foreground">{{ row.branch || "Shared" }}</span></template
            ><template #cell-delivery_fee="{ row }">{{
                format(row.delivery_fee)
            }}</template
            ><template #cell-eta_minutes="{ row }"
                >{{ row.eta_minutes }} min</template
            ><template #cell-is_active="{ row }"
                ><span
                    :class="row.is_active ? 'badge-success' : 'badge-outline'"
                    >{{ row.is_active ? "Active" : "Off" }}</span
                ></template
            ><template #actions="{ row }"
                ><RowActions
                    ><template #default="{ close }"
                        ><button
                            class="menu-item"
                            @click="
                                close();
                                openZone(row);
                            "
                        >
                            <Pencil class="size-4" /> Edit</button
                        ><button
                            class="menu-item"
                            @click="
                                close();
                                toggleZone(row);
                            "
                        >
                            <Power class="size-4" />
                            {{ row.is_active ? "Deactivate" : "Activate" }}
                        </button
                        ><button
                            class="menu-item text-destructive"
                            @click="
                                close();
                                deletingZone = row;
                            "
                        >
                            <Trash2 class="size-4" /> Delete
                        </button></template
                    ></RowActions
                ></template
            >
        </DataTable>
        <DataTable
            v-else
            :columns="riderColumns"
            :rows="displayedRiders"
            :loading="loading"
            actions
            item-label="riders"
            empty="No riders match these filters."
        >
            <template #cell-rider="{ row }"
                ><router-link
                    :to="{
                        name: 'delivery.rider',
                        params: { id: row.rider_id },
                        query: { from: 'setup' },
                    }"
                    class="font-medium text-foreground hover:text-primary hover:underline"
                    >{{ row.employee?.name || row.rider }}</router-link
                ><span
                    v-if="row.employee?.position"
                    class="block text-xs text-muted-foreground"
                    >{{
                        row.employee?.position
                    }}</span
                ></template
            ><template #cell-branch="{ row }"
                ><span class="text-muted-foreground">{{ row.branch || "Shared" }}</span></template
            ><template #cell-vehicle="{ row }">{{
                row.vehicle_label || row.vehicle
            }}</template
            ><template #cell-cash_collected="{ row }"
                ><span :class="row.cash_collected ? 'font-medium' : 'text-muted-foreground'">{{
                    format(row.cash_collected)
                }}</span
                ><span
                    v-if="row.cash_to_settle"
                    class="block text-xs text-amber-600"
                    >{{ format(row.cash_to_settle) }} to settle</span
                ></template
            ><template #cell-is_active="{ row }"
                ><span
                    :class="row.is_active ? 'badge-success' : 'badge-outline'"
                    >{{ row.is_active ? "Active" : "Off" }}</span
                ></template
            ><template #actions="{ row }"
                ><RowActions
                    ><template #default="{ close }"
                        ><button
                            class="menu-item"
                            @click="
                                close();
                                $router.push({
                                    name: 'delivery.rider',
                                    params: { id: row.rider_id },
                                    query: { from: 'setup' },
                                });
                            "
                        >
                            <Eye class="size-4" /> View rider</button
                        ><button
                            class="menu-item"
                            @click="
                                close();
                                openRider(row);
                            "
                        >
                            <Pencil class="size-4" /> Edit
                        </button></template
                    ></RowActions
                ></template
            >
        </DataTable>
        <teleport to="body"
            ><div
                v-if="zoneForm.open"
                class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center"
            >
                <div
                    class="fixed inset-0 bg-black/50"
                    @click="zoneForm.open = false"
                />
                <div
                    class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto"
                >
                    <h2 class="text-lg font-semibold">
                        {{ zoneForm.id ? "Edit zone" : "New zone" }}
                    </h2>
                    <div class="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                        <div class="sm:col-span-2">
                            <label class="label">Name</label
                            ><input
                                v-model="zoneForm.data.name"
                                class="input"
                            />
                        </div>
                        <div>
                            <label class="label">Estimated time (minutes)</label
                            ><NumberInput
                                v-model="zoneForm.data.eta_minutes"
                                min="1"
                                step="1"
                            />
                        </div>
                        <div>
                            <label class="label">Delivery fee (Rs)</label
                            ><NumberInput
                                v-model="zoneForm.data.delivery_fee_rs"
                                step=".01"
                                min="0"
                            />
                        </div>
                        <label
                            class="sm:col-span-2 flex items-center gap-2 text-sm"
                            ><input
                                v-model="zoneForm.data.is_active"
                                type="checkbox"
                            />
                            Active</label
                        >
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button
                            class="btn-ghost"
                            @click="zoneForm.open = false"
                        >
                            Cancel</button
                        ><button
                            class="btn-primary"
                            :disabled="busy || !zoneForm.data.name"
                            @click="saveZone"
                        >
                            Save
                        </button>
                    </div>
                </div>
            </div></teleport
        >
        <teleport to="body"
            ><div
                v-if="riderForm.open"
                class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center"
            >
                <div
                    class="fixed inset-0 bg-black/50"
                    @click="riderForm.open = false"
                />
                <div
                    class="card relative z-10 sm:max-h-[calc(100svh-2rem)] w-full max-w-sm sm:overflow-y-auto"
                >
                    <h2 class="text-lg font-semibold">
                        {{ riderForm.id ? "Edit rider" : "New rider" }}
                    </h2>
                    <div class="mt-4 space-y-3">
                        <div>
                            <label class="label">Employee</label
                            ><SearchableSelect
                                v-model="riderForm.data.employee_id"
                                :options="riderEmployeeOptions"
                                :clearable="false"
                                placeholder="Select employee"
                            />
                        </div>
                        <div
                            v-if="selectedEmployee"
                            class="rounded-lg border bg-muted/20 px-3 py-2 text-sm"
                        >
                            <div class="font-medium">
                                {{ selectedEmployee.name }}
                            </div>
                            <div class="text-muted-foreground">
                                {{
                                    selectedEmployee.position ||
                                    "Employee"
                                }}<span v-if="selectedEmployee.mobile">
                                    · {{ selectedEmployee.mobile }}</span
                                >
                            </div>
                        </div>
                        <div>
                            <label class="label">Vehicle</label
                            ><SearchableSelect
                                v-model="riderForm.data.vehicle"
                                :options="vehicleOptions"
                                :clearable="false"
                                placeholder="Select vehicle"
                            />
                        </div>
                        <label class="flex items-center gap-2 text-sm"
                            ><input
                                v-model="riderForm.data.is_active"
                                type="checkbox"
                            />
                            Active</label
                        >
                    </div>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button
                            class="btn-ghost"
                            @click="riderForm.open = false"
                        >
                            Cancel</button
                        ><button
                            class="btn-primary"
                            :disabled="
                                busy ||
                                !riderForm.data.employee_id ||
                                !riderForm.data.vehicle
                            "
                            @click="saveRider"
                        >
                            Save
                        </button>
                    </div>
                </div>
            </div></teleport
        >
        <!-- Delete a zone -->
        <teleport to="body">
            <div v-if="deletingZone" class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto p-4 sm:items-center">
                <div class="fixed inset-0 bg-black/50" @click="deletingZone = null"></div>
                <div class="card relative z-10 w-full max-w-sm">
                    <h2 class="text-lg font-semibold text-foreground">Delete {{ deletingZone.name }}?</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Only a zone no order or customer address uses can be deleted. To stop offering a zone
                        that has been used, deactivate it instead.
                    </p>
                    <div class="mt-6 flex flex-wrap justify-end gap-2">
                        <button class="btn-ghost" :disabled="busy" @click="deletingZone = null">Cancel</button>
                        <button class="btn-destructive" :disabled="busy" @click="confirmDeleteZone"><Trash2 class="size-4" /> Delete</button>
                    </div>
                </div>
            </div>
        </teleport>
    </div>
</template>
