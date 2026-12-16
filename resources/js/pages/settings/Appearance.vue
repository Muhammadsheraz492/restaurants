<script setup>
import { ref, computed, watch, onMounted, onBeforeUnmount } from 'vue';
import { SettingsApi } from '@/lib/settings';
import { useAuthStore } from '@/stores/auth';
import { applyTheme, hexToHsl } from '@/lib/theme';
import { receiptBody, receiptCss, thermalPrintCss } from '@/lib/print';
import ImageUpload from '@/components/ImageUpload.vue';
import { Palette, Receipt, Loader2, RotateCcw, Plus, Trash2, Check } from 'lucide-vue-next';
import { autoHideRef } from '@/lib/autoHide';

/* Making the software look like THIS restaurant: its logo, its colours, and the
 * wording on its receipts.
 *
 * Both halves preview live. The colour picker repaints the real app as you drag
 * — the sidebar, the buttons on this very page — because a swatch tells you
 * nothing about whether a colour is actually usable at 10% opacity behind a
 * badge. The receipt preview renders the same layout directives the till prints.
 */

const auth = useAuthStore();

const activeBranchLabel = computed(() => {
    const id = auth.user?.current_branch_id;
    if (id !== null && id !== undefined) {
        return auth.user?.branches?.find((branch) => String(branch.id) === String(id))?.name || 'Current branch';
    }

    return 'All branches';
});

const TABS = [
    // The logo moved to the receipt tab with the rest of what gets printed.
    { key: 'theme', label: 'Colours', icon: Palette },
    { key: 'receipt', label: 'Receipt', icon: Receipt },
];
const tab = ref('theme');

const loading = ref(true);
const saving = ref(false);
const error = autoHideRef('');
const notice = autoHideRef('');

const branding = ref({ business_name: '', logo_path: null, logo_url: null, primary_color: '#F2542D', accent_color: '#F2542D' });
const receipt = ref({ header_lines: [], footer_lines: [], footer: '', show_logo: true, show_branch: true, show_address: true, show_phone: true });
const defaults = ref({ primary_color: '#F2542D', accent_color: '#F2542D' });

// What was on the server when the screen opened. If the user walks away without
// saving, the live preview has to be undone — otherwise the app stays painted in
// a colour that was never actually saved.
let committed = null;

const preview = ref({ directives: [], source: '' });
const previewing = ref(false);

onMounted(async () => {
    await load();
    await loadPreview();
});

// Leaving without saving must not leave the app repainted.
onBeforeUnmount(() => {
    if (committed) applyTheme(committed);
});

async function load() {
    loading.value = true;
    error.value = '';
    try {
        const data = await SettingsApi.appearance();
        branding.value = data.branding;
        receipt.value = withFooterLines(data.receipt);
        defaults.value = data.defaults;
        committed = { ...data.branding };
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not load the appearance settings.';
    } finally {
        loading.value = false;
    }
}

const previewError = autoHideRef('');

async function loadPreview() {
    previewing.value = true;
    previewError.value = '';
    try {
        preview.value = await SettingsApi.receiptPreview();
    } catch (e) {
        // This used to swallow the reason, so a preview that failed to load
        // looked exactly like one that had nothing to show — and there was no
        // way to tell which from the screen.
        preview.value = { directives: [], source: '' };
        previewError.value = e.response?.data?.message || 'Could not load the receipt preview.';
    } finally {
        previewing.value = false;
    }
}

/* ---- Theme -------------------------------------------------------------- */
// Repaint as the picker moves; nothing is persisted until Save.
function previewColours() {
    applyTheme(branding.value);
}

// A starting point for owners who do not have a brand colour to hand.
const SWATCHES = [
    { name: 'Orange', primary: '#F2542D', accent: '#F2542D' },
    { name: 'Emerald', primary: '#0F9D6E', accent: '#F59E0B' },
    { name: 'Crimson', primary: '#D92348', accent: '#1F2937' },
    { name: 'Ocean', primary: '#1D6FD0', accent: '#F97316' },
    { name: 'Charcoal', primary: '#334155', accent: '#EA580C' },
];

function pickSwatch(s) {
    branding.value.primary_color = s.primary;
    branding.value.accent_color = s.accent;
    previewColours();
}

/**
 * Write the branding fields back and repaint.
 *
 * Both tabs call this with only the keys they own — the theme tab the two
 * colours, the receipt tab the name and the logo — because every field on the
 * endpoint is optional. Sending the whole object from either tab would let one
 * screen overwrite the other's work with whatever it happened to be holding.
 */
async function saveBranding(fields, message) {
    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = await SettingsApi.updateBranding(fields);
        branding.value = res.branding;
        committed = { ...res.branding };
        // Keep the signed-in session in step, so a refresh repaints the same way.
        if (auth.tenant) auth.tenant.branding = res.branding;
        applyTheme(res.branding);
        notice.value = message;

        return true;
    } catch (e) {
        error.value = e.response?.data?.message || 'Could not save the appearance.';

        return false;
    } finally {
        saving.value = false;
    }
}

async function saveTheme() {
    const saved = await saveBranding(
        {
            primary_color: branding.value.primary_color,
            accent_color: branding.value.accent_color,
        },
        'Colours saved.',
    );

    if (saved) loadPreview();
}

function resetColours() {
    branding.value.primary_color = defaults.value.primary_color;
    branding.value.accent_color = defaults.value.accent_color;
    previewColours();
    notice.value = 'Default colours shown. Press Save appearance to keep them.';
}

/* ---- Receipt ------------------------------------------------------------ */
function addHeaderLine() {
    if (receipt.value.header_lines.length < 5) receipt.value.header_lines.push('');
}
function removeHeaderLine(i) {
    receipt.value.header_lines.splice(i, 1);
}
function addFooterLine() {
    if (receipt.value.footer_lines.length < 5) receipt.value.footer_lines.push('');
}
function removeFooterLine(i) {
    receipt.value.footer_lines.splice(i, 1);
}

// A server that predates footer lists sends only `footer`; show it as line one.
function withFooterLines(r) {
    const lines = Array.isArray(r.footer_lines) ? r.footer_lines : (r.footer ? [r.footer] : []);

    return { ...r, footer_lines: [...lines] };
}

async function saveReceipt() {
    // The name and the logo live on this tab now — they are things the guest
    // reads off the paper, not app chrome — so saving the receipt has to put
    // them away too, or the two halves of one screen would need two saves.
    if (! await saveBranding(
        {
            business_name: branding.value.business_name,
            logo_path: branding.value.logo_path,
        },
        'Receipt settings saved.',
    )) {
        return;
    }

    saving.value = true;
    error.value = '';
    notice.value = '';
    try {
        const res = await SettingsApi.updateReceiptSettings({
            header_lines: receipt.value.header_lines,
            footer_lines: receipt.value.footer_lines,
            show_logo: receipt.value.show_logo,
            show_branch: receipt.value.show_branch,
            show_address: receipt.value.show_address,
            show_phone: receipt.value.show_phone,
        });
        receipt.value = withFooterLines(res.receipt);
        notice.value = 'Receipt settings saved.';
        await loadPreview();
    } catch (e) {
        error.value =
            Object.values(e.response?.data?.errors || {})[0]?.[0] ||
            e.response?.data?.message ||
            'Could not save the receipt settings.';
    } finally {
        saving.value = false;
    }
}

/* ---- Receipt preview rendering ------------------------------------------
 * The SAME renderer the till prints with (receiptBody), drawn on screen at
 * 80mm inside a scoped shadow root so the receipt's own stylesheet cannot
 * leak into the app and the app's cannot restyle the receipt. The preview is
 * the receipt, not an impression of it.
 */
const paperHost = ref(null);
let shadow = null;

const previewRows = computed(() => preview.value.directives || []);

/**
 * The directives with the letterhead repainted from the boxes on this screen.
 *
 * The server builds the preview from what is SAVED, so without this the paper
 * only caught up with a name or a logo after the save — which is the wrong way
 * round for a preview. Each letterhead directive carries the `field` it came
 * from, so the ones this screen owns are swapped for their live values and
 * everything else is left exactly as the server drew it.
 */
/*
 * The logo the receipt preview should draw, driven by the PATH.
 *
 * logo_url is what the page was loaded with and is only refreshed on save, so
 * reading it meant a removed logo went on printing in the preview, and a newly
 * uploaded one showed the old picture until the save. No path, no logo; a path
 * that is still the saved one uses the saved URL; a new one is read straight
 * from where the upload put it.
 */
const logoPreviewUrl = computed(() => {
    const path = branding.value.logo_path;
    if (!path) return null;
    if (path === committed?.logo_path && branding.value.logo_url) return branding.value.logo_url;

    return `/storage/${path}`;
});

const livePreviewRows = computed(() => {
    const rows = [];
    let linesDone = false;
    let footerDone = false;

    for (const row of previewRows.value) {
        switch (row.field) {
            case 'logo':
                // Both the picture and the "print the logo" tick are on screen.
                if (receipt.value.show_logo === false || !logoPreviewUrl.value) break;
                rows.push({ ...row, url: logoPreviewUrl.value });
                break;

            case 'business_name':
                rows.push({ ...row, text: branding.value.business_name || row.text });
                break;

            case 'branch':
                if (receipt.value.show_branch !== false) rows.push(row);
                break;

            case 'address':
                if (receipt.value.show_address !== false) rows.push(row);
                break;

            case 'phone':
                if (receipt.value.show_phone !== false) rows.push(row);
                break;

            case 'header_line':
                // The saved lines are dropped wholesale and the typed ones put
                // in their place, once, where the first of them used to sit.
                if (linesDone) break;
                linesDone = true;
                for (const line of receipt.value.header_lines || []) {
                    if (String(line).trim()) rows.push({ ...row, text: line });
                }
                break;

            case 'footer':
                // Same as the header lines: the saved ones are swapped for the
                // typed ones, once, where the first of them sat.
                if (footerDone) break;
                footerDone = true;
                for (const line of receipt.value.footer_lines || []) {
                    if (String(line).trim()) rows.push({ ...row, text: line });
                }
                break;

            default:
                rows.push(row);
        }
    }

    // Anything added to a receipt that was SAVED without it has no directive to
    // patch, so it has to be inserted rather than swapped.
    if (receipt.value.show_logo !== false
        && logoPreviewUrl.value
        && !rows.some((r) => r.kind === 'logo')) {
        rows.unshift({ kind: 'logo', url: logoPreviewUrl.value, section: 'header', field: 'logo' });
    }

    if (!linesDone) {
        const typed = (receipt.value.header_lines || []).filter((l) => String(l).trim());

        if (typed.length) {
            // They go where the server would have put them: at the end of the
            // letterhead, just before the rule that closes it off.
            const close = rows.findIndex((r) => r.kind === 'rule' && r.section === 'header');
            const at = close === -1 ? rows.length : close;

            rows.splice(at, 0, ...typed.map((text) => ({
                kind: 'text', text, align: 'center', bold: false, size: 1,
                section: 'header', style: 'sub', field: 'header_line',
            })));
        }
    }

    // Footer lines typed onto a receipt that was saved with none: they go
    // after the blank spacer of the footer block, or before the paper feed.
    if (!footerDone) {
        const typed = (receipt.value.footer_lines || []).filter((l) => String(l).trim());

        if (typed.length) {
            // Above the software credit, which always closes the paper.
            const lastFooter = rows.findLastIndex((r) => r.section === 'footer' && r.field !== 'credit');
            const feed = rows.findIndex((r) => r.kind === 'feed');
            const at = lastFooter !== -1 ? lastFooter + 1 : (feed === -1 ? rows.length : feed);

            rows.splice(at, 0, ...typed.map((text) => ({
                kind: 'text', text, align: 'center', bold: false, size: 1,
                section: 'footer', field: 'footer',
            })));
        }
    }

    return rows;
});

// The accent the receipt is drawn in — the saved primary/accent, falling back
// to the shipped palette while the user is still picking.
const previewAccent = computed(() => {
    const saved = committed?.accent_color || branding.value.accent_color;
    const hsl = hexToHsl(saved);
    return hsl ? `hsl(${hsl[0]} ${hsl[1]}% ${hsl[2]}%)` : '#F2542D';
});

/**
 * The shadow root the paper is drawn into.
 *
 * Attached on demand rather than once on mount. Attaching it in `onMounted`
 * left two ways to end up with a permanently blank preview: `renderPaper`
 * returned silently whenever the root was missing and nothing ever retried,
 * and re-entering the screen called `attachShadow` a second time on an element
 * that already hosts one — which throws, and takes the render down with it.
 * Reusing an existing `shadowRoot` covers both.
 */
function paperShadow() {
    const host = paperHost.value;

    if (!host) return null;

    if (!shadow || shadow.host !== host) {
        shadow = host.shadowRoot || host.attachShadow({ mode: 'open' });
    }

    return shadow;
}

function renderPaper() {
    const root = paperShadow();

    if (!root) return;

    // The thermal overrides go on too. They are what the printer actually
    // receives — black-only ink, no synthesised bold, no smoothing — so
    // leaving them off meant the screen showed a receipt nobody is handed.
    root.innerHTML = `<style>${receiptCss(previewAccent.value)}${thermalPrintCss()}</style>`
        + receiptBody(livePreviewRows.value);
}

onMounted(renderPaper);

/*
 * `tab` is watched alongside the content.
 *
 * The paper only exists on the receipt tab, and the page opens on the colours
 * one — so by the time the host is finally in the DOM the directives have long
 * since settled and a watcher on those alone has nothing left to fire on. That
 * is why the preview came up blank until Refresh was pressed: Refresh replaced
 * `preview`, which was the only thing that could still trigger a draw.
 *
 * `flush: 'post'` so the host is in the DOM when the callback runs, on the tab
 * switch and on the first reveal by v-show alike.
 */
watch(
    [tab, livePreviewRows, previewAccent],
    renderPaper,
    { deep: true, flush: 'post' },
);

onBeforeUnmount(() => {
    shadow = null;
});
</script>

<template>
    <div class="space-y-6">
        <div class="flex flex-wrap items-end justify-between gap-4">
            <div>
                <h1 class="flex items-center gap-2 text-2xl font-semibold tracking-tight">
                    <Palette class="size-6 text-primary" /> Appearance
                </h1>
                <p class="text-sm text-muted-foreground">
                    Your logo, your colours, and what the guest reads on the receipt
                </p>
            </div>
        </div>

        <p v-if="notice" class="rounded-lg border border-primary/30 bg-primary/5 px-4 py-3 text-sm text-primary">{{ notice }}</p>
        <p v-if="error" class="rounded-lg border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive">{{ error }}</p>

        <div class="flex flex-wrap items-center gap-1">
            <button v-for="t in TABS" :key="t.key" class="tab" :class="tab === t.key ? 'tab-active' : ''" @click="tab = t.key">
                <component :is="t.icon" class="size-4" /> {{ t.label }}
            </button>
        </div>

        <p v-if="loading" class="text-muted-foreground">Loading…</p>

        <!-- The paper only sits beside the tab that changes it. On the colours
             tab there is nothing to compare it against, and a second column
             there just squeezes the swatches. -->
        <div v-else class="grid gap-6" :class="tab === 'theme' ? '' : 'lg:grid-cols-[minmax(0,1fr)_21rem]'">
            <!-- ---------------- Colours ---------------- -->
            <div v-if="tab === 'theme'" class="space-y-6">
                <div class="card !p-5">
                    <h2 class="font-semibold">Colours</h2>
                    <p class="mt-0.5 text-sm text-muted-foreground">
                        The whole app repaints as you choose — the sidebar and the buttons on this page included.
                        Nothing is kept until you save.
                    </p>

                    <div class="mt-4 grid gap-5 sm:grid-cols-2">
                        <div>
                            <label class="label">Primary colour</label>
                            <div class="flex items-center gap-2">
                                <input
                                    v-model="branding.primary_color"
                                    type="color"
                                    class="size-10 shrink-0 cursor-pointer rounded-md border bg-card p-1"
                                    @input="previewColours"
                                />
                                <input v-model="branding.primary_color" class="input font-mono uppercase" @change="previewColours" />
                            </div>
                            <p class="mt-1 text-xs text-muted-foreground">Buttons, links, active nav, focus rings.</p>
                        </div>
                        <div>
                            <label class="label">Accent colour</label>
                            <div class="flex items-center gap-2">
                                <input
                                    v-model="branding.accent_color"
                                    type="color"
                                    class="size-10 shrink-0 cursor-pointer rounded-md border bg-card p-1"
                                    @input="previewColours"
                                />
                                <input v-model="branding.accent_color" class="input font-mono uppercase" @change="previewColours" />
                            </div>
                            <p class="mt-1 text-xs text-muted-foreground">Highlights and secondary calls to action.</p>
                        </div>
                    </div>

                    <div class="mt-5">
                        <label class="label">Presets</label>
                        <div class="flex flex-wrap gap-2">
                            <button
                                v-for="s in SWATCHES"
                                :key="s.name"
                                class="flex items-center gap-2 rounded-lg border px-3 py-2 text-sm transition-colors hover:bg-accent"
                                @click="pickSwatch(s)"
                            >
                                <span class="size-4 rounded-full" :style="{ background: s.primary }"></span>
                                <span class="size-4 rounded-full" :style="{ background: s.accent }"></span>
                                {{ s.name }}
                                <Check v-if="branding.primary_color?.toUpperCase() === s.primary" class="size-3.5 text-primary" />
                            </button>
                        </div>
                    </div>

                    <!-- Live sample: the tokens in the shapes they actually appear in. -->
                    <div class="mt-5 rounded-lg border p-4">
                        <p class="mb-3 text-xs font-medium uppercase tracking-wide text-muted-foreground">Preview</p>
                        <div class="flex flex-wrap items-center gap-2">
                            <button class="btn-primary">Charge Rs 1,180</button>
                            <button class="btn-accent">Send to kitchen</button>
                            <button class="btn-outline">Cancel</button>
                            <span class="badge-success">Completed</span>
                            <span class="badge-warning">Open</span>
                            <span class="tab tab-active">Active tab</span>
                        </div>
                    </div>

                    <div class="mt-5 flex flex-wrap justify-end gap-2">
                        <button class="btn-outline" :disabled="saving" @click="resetColours">
                            <RotateCcw class="size-4" /> Reset to default
                        </button>
                        <button class="btn-primary" :disabled="saving" @click="saveTheme">
                            <Loader2 v-if="saving" class="size-4 animate-spin" /> Save appearance
                        </button>
                    </div>
                </div>
            </div>

            <!-- ---------------- Receipt ---------------- -->
            <div v-else class="space-y-6">
                <!-- The name and the logo are what the guest reads off the top
                     of the paper, so they belong on the tab that shows the
                     paper rather than with the app's colours. -->
                <div class="card !p-5">
                    <h2 class="font-semibold">Name &amp; logo</h2>
                    <p class="mt-0.5 text-sm text-muted-foreground">
                        Printed at the top of every receipt. This identity is shared by the tenant.
                    </p>

                    <div class="mt-4 space-y-4">
                        <div>
                            <label class="label">Restaurant name</label>
                            <input v-model="branding.business_name" class="input" maxlength="80" placeholder="Demo Restaurant" />
                            <p class="mt-1 text-xs text-muted-foreground">
                                Defaults to the name on your account — change it if the name over the door is different.
                            </p>
                        </div>

                        <div class="max-w-xs">
                            <ImageUpload
                                v-model="branding.logo_path"
                                :url="branding.logo_url"
                                folder="branding"
                                label="Logo"
                                hint="JPG, PNG or WebP up to 4 MB. A square or wide image on a plain background prints best."
                            />
                        </div>
                    </div>
                </div>

                <div class="card !p-5">
                <h2 class="font-semibold">Wording</h2>
                <p class="mt-0.5 text-sm text-muted-foreground">
                    Editing {{ activeBranchLabel }}. These values override the tenant defaults for that branch.
                </p>

                <div class="mt-4 space-y-5">
                    <div>
                        <label class="label">Extra header lines</label>
                        <p class="mb-2 text-xs text-muted-foreground">
                            Printed under the branch details — an NTN, a slogan, a delivery hotline. Up to five.
                        </p>
                        <div class="space-y-2">
                            <div v-for="(line, i) in receipt.header_lines" :key="i" class="flex items-center gap-2">
                                <input v-model="receipt.header_lines[i]" class="input" placeholder="NTN 1234567-8" maxlength="60" />
                                <button class="btn-ghost !h-9 !w-9 !px-0 text-destructive" @click="removeHeaderLine(i)">
                                    <Trash2 class="size-4" />
                                </button>
                            </div>
                        </div>
                        <button
                            v-if="receipt.header_lines.length < 5"
                            class="btn-outline !h-8 mt-2 !text-xs"
                            @click="addHeaderLine"
                        >
                            <Plus class="size-3.5" /> Add line
                        </button>
                    </div>

                    <div>
                        <label class="label">Footer lines</label>
                        <p class="mb-2 text-xs text-muted-foreground">
                            Printed at the bottom of the receipt, one per row — a thank-you, a return policy, Wi-Fi details. Up to five.
                        </p>
                        <div class="space-y-2">
                            <div v-for="(line, i) in receipt.footer_lines" :key="i" class="flex items-center gap-2">
                                <input
                                    v-model="receipt.footer_lines[i]"
                                    class="input"
                                    :placeholder="i === 0 ? 'Thank you!' : 'Please visit again'"
                                    maxlength="120"
                                />
                                <button class="btn-ghost !h-9 !w-9 !px-0 text-destructive" @click="removeFooterLine(i)">
                                    <Trash2 class="size-4" />
                                </button>
                            </div>
                        </div>
                        <button
                            v-if="receipt.footer_lines.length < 5"
                            class="btn-outline !h-8 mt-2 !text-xs"
                            @click="addFooterLine"
                        >
                            <Plus class="size-3.5" /> Add line
                        </button>
                    </div>

                    <div class="space-y-2">
                        <label class="flex items-center gap-2 text-sm">
                            <input v-model="receipt.show_logo" type="checkbox" class="size-4" /> Print the logo
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input v-model="receipt.show_branch" type="checkbox" class="size-4" /> Print the branch name
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input v-model="receipt.show_address" type="checkbox" class="size-4" /> Print the branch address
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input v-model="receipt.show_phone" type="checkbox" class="size-4" /> Print the branch phone
                        </label>
                    </div>

                    <div class="flex justify-end">
                        <button class="btn-primary" :disabled="saving" @click="saveReceipt">
                            <Loader2 v-if="saving" class="size-4 animate-spin" /> Save receipt settings
                        </button>
                    </div>
                </div>
                </div>
            </div>

            <!-- ---------------- The paper ---------------- -->
            <div v-if="tab !== 'theme'" class="lg:sticky lg:top-4 lg:self-start">
                <div class="table-card">
                    <div class="flex items-center justify-between gap-2 border-b px-4 py-2.5">
                        <span class="text-sm font-medium">Receipt preview</span>
                        <span class="flex items-center gap-2">
                            <span class="text-xs text-muted-foreground">{{ preview.source }}</span>
                            <button class="btn-ghost !h-7 !px-2 !text-xs" :disabled="previewing" @click="loadPreview">
                                Refresh
                            </button>
                        </span>
                    </div>

                    <!--
                        Capped and scrolled, so the length of a receipt never
                        decides the length of the page: a long basket used to
                        stretch this column and drag the form beside it down
                        with it. The paper scrolls inside its own box instead.
                    -->
                    <div class="max-h-[32rem] overflow-y-auto p-3">
                        <p v-if="previewing" class="py-10 text-center"><Loader2 class="mx-auto size-5 animate-spin text-muted-foreground" /></p>
                        <p v-else-if="previewError" class="rounded-lg border border-destructive/30 bg-destructive/5 px-3 py-2.5 text-sm text-destructive">
                            {{ previewError }}
                        </p>
                        <p v-else-if="!previewRows.length" class="py-10 text-center text-sm text-muted-foreground">
                            Nothing to preview yet.
                        </p>
                        <!--
                            80mm at the printer's own proportions, rendered by
                            the same code path that drives the paper, then shrunk
                            to fit the column.

                            `zoom` rather than a transform: a transform scales
                            what is painted but not the space it takes, so the
                            box would keep the full-size height and leave a band
                            of white under a shrunken receipt.
                        -->
                        <div
                            v-show="previewRows.length"
                            ref="paperHost"
                            class="mx-auto w-[76mm] rounded-lg border bg-white px-2 py-3 shadow-sm"
                            style="zoom: 0.72"
                        ></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</template>
