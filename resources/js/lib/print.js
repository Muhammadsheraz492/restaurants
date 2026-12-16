import { useAuthStore } from '@/stores/auth';

/**
 * Receipt printing helpers.
 *
 * Customer receipt:
 * - Larger thermal-friendly typography
 * - No item-wise discount column
 * - No outer border above/below items table
 * - Stronger invoice/meta information
 * - Solid, clean separators
 * - Black-only thermal output
 */


/* =========================================================
 * BASIC HELPERS
 * ========================================================= */

function esc(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;');
}


/**
 * Money as it goes on the paper.
 *
 * The server has already formatted every figure with the tenant's currency
 * ("Rs 1,280.00"); this strips the symbol and reprints the number - whole
 * rupees without ".00" - so the columns line up whatever the symbol's width
 * and the paper stays as narrow as it can.
 */
export function paperMoney(value) {
    const number = Number(
        String(value ?? '')
            .replace(/[^\d.-]/g, '')
    );

    if (!Number.isFinite(number)) {
        return String(value ?? '');
    }


    const whole = Math.round(number);


    /*
     * A figure with paisa keeps its decimals; a whole-rupee one prints without.
     *
     * Rounding a figure on its own makes the lines stop adding up: tax of
     * Rs 679.20 printed as "679" beside rounding of "-0.20" leaves the guest
     * a receipt whose lines do not make the total. Kept exact, they always do.
     */
    if (Math.abs(number - whole) >= 0.005) {
        return number
            .toLocaleString(
                'en-US',
                {
                    minimumFractionDigits: 2,

                    maximumFractionDigits: 2,
                }
            );
    }


    /* Math.round(-0.4) is -0, and -0 prints as "-0". */
    return (whole === 0 ? 0 : whole)
        .toLocaleString('en-US');
}


/* =========================================================
 * PRINT WIDTH
 * ========================================================= */

/**
 * How wide (mm) the receipt and kitchen slip are drawn, from the branch's
 * POS settings (Settings → Point of sale). An 80mm roll's head reaches only
 * ~72mm, and many printers less or offset to the right, which cut off the
 * Total column. 68 is the safe default.
 */
export const PRINT_WIDTH_DEFAULT = 68;

export function printWidthMm() {
    try {
        const value = Number(useAuthStore().tenant?.pos?.print_width_mm);

        return value >= 40 && value <= 80 ? value : PRINT_WIDTH_DEFAULT;
    } catch {
        return PRINT_WIDTH_DEFAULT;
    }
}


/**
 * Make the printed page exactly as long as the receipt.
 *
 * Without a page size Chrome uses the paper chosen in the print dialog
 * (e.g. "80 x 297mm"), and the printer feeds out the whole sheet: a short
 * receipt came out with a long blank tail. So once the receipt is laid
 * out, measure it and declare a page of that size. The page width is
 * what the driver's paper really is (72mm for an 80mm roll, 48mm for a
 * 58mm roll); the receipt itself stays inside printWidthMm().
 */
export function fitPageToContent(doc) {
    try {
        const body = doc?.body;
        if (!body) return;

        const pxPerMm = 96 / 25.4;
        const heightMm = Math.ceil(body.scrollHeight / pxPerMm) + 1;
        const widthMm = Math.max(printWidthMm(), printWidthMm() <= 48 ? 48 : 72);

        const style = doc.createElement('style');
        style.textContent = `@page { size: ${widthMm}mm ${Math.max(heightMm, 20)}mm; margin: 0; }`;
        doc.head.appendChild(style);
    } catch {
        // Measuring failed: print on the dialog's paper as before.
    }
}


/* =========================================================
 * BRAND COLOR
 * ========================================================= */

export function accentColour() {
    try {
        const value = getComputedStyle(
            document.documentElement
        )
            .getPropertyValue('--brand')
            .trim();

        return value
            ? `hsl(${value})`
            : '#F2542D';

    } catch {
        return '#F2542D';
    }
}


/* =========================================================
 * RECEIPT CSS
 * ========================================================= */

export function receiptCss(accent = '#F2542D') {
    return `

/* =========================================================
   RECEIPT BASE

   Thermal paper prints one colour at one dot size, so weight
   is the wrong tool for emphasis: at 700 everything blooms
   into a grey slab and nothing stands out. The paper reads
   best at REGULAR weight, set as large as 80mm allows, with
   bold kept for the few things that are genuinely scanned —
   the values in the meta block, the column heads, the totals.
   ========================================================= */

.rcpt {
    --accent: ${accent};

    /* One type scale. Every rule below is a step on it, so the
       receipt can be made bigger or smaller in one place. */
    --fs-xs: 12px;
    --fs-sm: 13px;
    --fs-md: 15px;
    --fs-lg: 17px;
    --fs-xl: 20px;
    --fs-title: 23px;

    /* Two weights, not five. */
    --w-text: 400;
    --w-bold: 700;

    /* Black on white, and the hairline every separator uses. */
    --ink: #000;
    --line: 1px solid #000;
    --line-strong: 2px solid #000;
    --line-soft: 1px dotted #000;

    width: 100%;

    box-sizing: border-box;

    font-family:
        Arial,
        Helvetica,
        sans-serif;

    font-size: var(--fs-md);

    font-weight: var(--w-text);

    /* Tight enough that the larger type still fits the roll. */
    line-height: 1.3;

    color: var(--ink);
}


.rcpt .b,
.rcpt .bk {
    font-weight: var(--w-bold);
}


.rcpt .num {
    font-variant-numeric: tabular-nums;
}


.rcpt .center {
    text-align: center;
}


/* The screen's colour vocabulary means nothing on a one-colour
   printer. Everything resolves to ink. */
.rcpt .red,
.rcpt .red-dark,
.rcpt .green,
.rcpt .muted {
    color: var(--ink);
}


/* =========================================================
   HEADER
   ========================================================= */

.rcpt .head {
    text-align: center;

    margin-bottom: 8px;
}


.rcpt .logo {
    margin:
        0
        auto
        6px;

    text-align: center;
}


.rcpt .logo img {
    display: inline-block;

    max-width: 100%;

    max-height: 76px;

    object-fit: contain;
}


.rcpt .title {
    font-size: var(--fs-title);

    font-weight: var(--w-bold);

    line-height: 1.15;

    letter-spacing: 0;
}


.rcpt .rsub {
    margin-top: 3px;

    font-size: var(--fs-md);

    font-weight: var(--w-text);

    line-height: 1.3;
}


.rcpt .store-meta {
    margin-top: 2px;

    font-size: var(--fs-sm);

    font-weight: var(--w-text);

    line-height: 1.3;
}


.rcpt .banner {
    margin: 5px 0;

    font-size: var(--fs-sm);

    font-weight: var(--w-bold);

    letter-spacing: 0;
}


/* =========================================================
   GENERAL RULES
   ========================================================= */

.rcpt .rule {
    border: 0;

    border-top: var(--line);

    margin:
        7px
        0;
}


.rcpt .rule.accent {
    border: 0;

    border-top: var(--line-strong);

    margin:
        8px
        0;
}


.rcpt .rule.tight {
    margin:
        4px
        0;
}


.rcpt .feed {
    /* Two of these end the receipt: just enough paper past the last
       line for the cutter, without a blank tail. */
    height: 2.5mm;
}


/* =========================================================
   GENERIC ROW
   ========================================================= */

.rcpt .row {
    display: flex;

    justify-content: space-between;

    align-items: baseline;

    gap: 10px;
}


.rcpt .row > span {
    min-width: 0;
}


.rcpt .row > span:first-child {
    flex: 1;
}


.rcpt .row > span:last-child {
    flex: none;

    max-width: 65%;

    text-align: right;

    overflow-wrap: anywhere;
}


/* =========================================================
   INVOICE META

   Invoice #   ->  the label, set light
   Date            the value, set bold and right-aligned
   Operator        so the eye runs down the right edge
   Customer
   ========================================================= */

.rcpt .info {
    margin:
        6px
        0
        8px;

    font-size: var(--fs-md);

    font-weight: var(--w-text);

    /* These four lines are read as one block, not as four separate
       facts, so they sit closer together than body copy does. */
    line-height: 1.28;
}


.rcpt .info .row {
    padding:
        1px
        0;
}


.rcpt .info .ml {
    font-size: var(--fs-md);

    font-weight: var(--w-text);

    text-transform: none;
}


/* The value half of every meta row, whether or not it is a number. */
.rcpt .info .row > span:last-child,
.rcpt .info .num {
    font-size: var(--fs-md);

    font-weight: var(--w-bold);
}


/* =========================================================
   ITEMS TABLE

   Item | Qty | Price | Total

   Ruled top and bottom: the block reads as a table rather
   than as loose lines, and the last item is closed off from
   the totals under it. Rows inside are separated by a dotted
   hairline, which is lighter on the eye than a solid one at
   this many rows.
   ========================================================= */

.rcpt table.items {
    width: 100%;

    border: 0;

    border-collapse: collapse;

    border-spacing: 0;

    table-layout: fixed;

    margin:
        4px
        0
        8px;

    font-size: var(--fs-md);
}


/*
 * Column widths.
 */
.rcpt table.items th:nth-child(1),
.rcpt table.items td:nth-child(1) {
    width: 46%;
}


.rcpt table.items th:nth-child(2),
.rcpt table.items td:nth-child(2) {
    width: 11%;
}


.rcpt table.items th:nth-child(3),
.rcpt table.items td:nth-child(3) {
    width: 19%;
}


.rcpt table.items th:nth-child(4),
.rcpt table.items td:nth-child(4) {
    width: 24%;
}


.rcpt table.items th {
    border: 0;

    /* The head's own rule, closing the block off from the meta
       above it, and a second under the labels. */
    border-top: var(--line);

    border-bottom: var(--line);

    padding:
        5px
        2px
        6px;

    text-align: left;

    font-size: var(--fs-sm);

    font-weight: var(--w-bold);

    line-height: 1.2;

    letter-spacing: 0;
}


.rcpt table.items td {
    border: 0;

    border-bottom: var(--line-soft);

    padding:
        6px
        2px;

    font-size: var(--fs-md);

    font-weight: var(--w-text);

    line-height: 1.3;

    vertical-align: top;

    word-break: break-word;

    overflow-wrap: anywhere;
}


/* The foot of the table: a solid rule, so the last item does
   not run into the totals. */
.rcpt table.items tbody tr:last-child td {
    border-bottom: var(--line);
}


.rcpt table.items th.r,
.rcpt table.items td.r {
    text-align: right;
}


.rcpt table.items th.c,
.rcpt table.items td.c {
    text-align: center;
}


.rcpt table.items tr {
    page-break-inside: avoid;

    break-inside: avoid;
}


/* =========================================================
   ITEM SUB ROWS
   Add-ons / halves / adjustments
   ========================================================= */

/*
 * A sub-row belongs to the item above it, so the separator has
 * to fall after the whole GROUP — a rule drawn between a dish
 * and its own add-ons reads as two separate purchases. Any row
 * that is followed by a sub-row therefore gives its rule up to
 * whichever sub-row ends the group.
 */
.rcpt table.items tr:has(+ tr.isub) td {
    border-bottom: 0;
}


.rcpt table.items tr.isub td {
    padding:
        0
        2px
        5px;

    font-size: var(--fs-sm);

    font-weight: var(--w-text);

    line-height: 1.25;
}


/* Several sub-rows in a run (a deal's parts) sit close together;
   only the last one keeps the gap before the next item. */
.rcpt table.items tr.isub:has(+ tr.isub) td {
    padding-bottom: 1px;
}


/* What came in a deal: indented under the deal's one price. */
.rcpt table.items tr.isub.icomp td {
    padding-left: 10px;
}

.rcpt table.items tr.isub.icomp td::before {
    content: '- ';
}


/* The group that ends the table still closes the block off. */
.rcpt table.items tbody tr.isub:last-child td {
    border-bottom: var(--line);
}


.rcpt .isub .neg {
    color: var(--ink);
}


/* =========================================================
   TOTALS
   ========================================================= */

.rcpt .totals-wrap {
    display: flex;

    justify-content: flex-end;

    margin-top: 10px;
}


.rcpt .totals-box {
    width: 74%;

    font-size: var(--fs-md);

    font-weight: var(--w-text);
}


.rcpt .tot-row {
    display: flex;

    justify-content: space-between;

    align-items: baseline;

    gap: 10px;

    padding:
        3px
        2px;

    font-size: var(--fs-md);
}


.rcpt .tot-row .num {
    font-size: var(--fs-md);

    font-weight: var(--w-bold);
}


.rcpt .tot-row .num.neg {
    color: var(--ink);
}


.rcpt .tot-row.bordertop {
    border-top: var(--line);
}


/* The one figure the customer actually looks for. */
.rcpt .tot-row.grand {
    margin-top: 3px;

    padding:
        6px
        2px;

    border-top: var(--line-strong);

    border-bottom: var(--line-strong);

    font-size: var(--fs-xl);

    font-weight: var(--w-bold);
}


.rcpt .tot-row.grand .num {
    font-size: var(--fs-xl);

    font-weight: var(--w-bold);
}


/* =========================================================
   PAYMENT
   ========================================================= */

.rcpt .plain-pay {
    display: flex;

    justify-content: space-between;

    align-items: baseline;

    gap: 10px;

    padding:
        3px
        2px;

    font-size: var(--fs-md);

    font-weight: var(--w-text);
}


.rcpt .plain-pay.sub {
    font-size: var(--fs-sm);

    font-weight: var(--w-text);
}


.rcpt .plain-pay .num {
    font-size: var(--fs-md);

    font-weight: var(--w-bold);
}


.rcpt .plain-pay .num.green,
.rcpt .plain-pay .num.red-dark {
    color: var(--ink);
}


.rcpt .plain-pay.bordertop {
    margin-top: 3px;

    padding-top: 6px;

    border-top: var(--line);
}


/* =========================================================
   PAYMENT STATUS
   ========================================================= */

.rcpt .pstatus {
    margin-top: 8px;

    text-align: center;

    font-size: var(--fs-lg);

    font-weight: var(--w-bold);

    letter-spacing: 0;
}


.rcpt .pstatus.tone-success,
.rcpt .pstatus.tone-warning,
.rcpt .pstatus.tone-danger {
    color: var(--ink);
}


/* =========================================================
   CREDIT
   ========================================================= */

.rcpt .credit-box {
    margin-top: 10px;

    border: var(--line-strong);

    padding: 7px;

    page-break-inside: avoid;

    break-inside: avoid;
}


.rcpt .credit-grid {
    display: flex;

    text-align: center;
}


.rcpt .credit-col {
    flex: 1;
}


.rcpt .credit-label {
    font-size: var(--fs-xs);

    font-weight: var(--w-text);
}


.rcpt .credit-val {
    margin-top: 3px;

    font-size: var(--fs-lg);

    font-weight: var(--w-bold);
}


/* =========================================================
   FISCAL
   ========================================================= */

.rcpt .fiscal {
    margin-top: 9px;

    text-align: center;

    font-size: var(--fs-sm);

    font-weight: var(--w-text);

    line-height: 1.35;
}


.rcpt .qrtext {
    margin-top: 5px;

    text-align: center;

    font-size: var(--fs-xs);

    font-weight: var(--w-text);

    line-height: 1.3;

    word-break: break-all;
}


/* =========================================================
   FOOTER
   ========================================================= */

.rcpt .foot {
    margin-top: 11px;

    padding-top: 8px;

    border-top: var(--line);

    text-align: center;

    font-size: var(--fs-lg);

    font-weight: var(--w-bold);

    line-height: 1.35;
}

/* The developer credit under the footer. Kept quiet by SIZE, not
   colour: a thermal head cannot print grey, it dithers it into a
   speckle that is barely readable on paper. So it prints in solid
   black, small and regular weight, which reads as a signature
   rather than part of the bill. */
.rcpt .foot-credit {
    margin-top: 6px;

    text-align: center;

    font-size: var(--fs-xs);

    font-weight: var(--w-text);

    letter-spacing: 0.2px;

    color: #000 !important;

    line-height: 1.3;
}

/* Further footer lines sit under the first, inside the same divider. */
.rcpt .foot + .foot {
    margin-top: 2px;

    padding-top: 0;

    border-top: 0;
}


.rcpt .footspace {
    height: 2mm;
}

`;
}


/* =========================================================
 * THERMAL PRINT OVERRIDES
 * ========================================================= */

export function thermalPrintCss() {
    return `

.rcpt {
    font-family:
        Arial,
        Helvetica,
        sans-serif !important;

    color: #000 !important;
}


.rcpt,
.rcpt * {
    color: #000 !important;

    text-shadow: none !important;

    filter: none !important;
}


/*
 * A thermal head burns one dot size, so anything the browser
 * would render as a shade of grey comes out as either a dot or
 * nothing — which is what turns light text into gaps. Printing
 * the glyphs unsmoothed keeps the regular weight crisp instead
 * of letting antialiasing thin it away.
 */
.rcpt,
.rcpt * {
    -webkit-font-smoothing: none !important;

    font-smooth: never !important;

    print-color-adjust: exact !important;

    -webkit-print-color-adjust: exact !important;
}


/*
 * Never let the printer host fake a bold for us. A synthesised
 * bold on a thermal head is a smear, and it is the reason the
 * old receipt's headings closed up. Real Arial Bold, or the
 * regular face — nothing in between.
 */
.rcpt .b,
.rcpt .bk,
.rcpt .title,
.rcpt .foot,
.rcpt .pstatus,
.rcpt table.items th,
.rcpt .tot-row .num,
.rcpt .tot-row.grand,
.rcpt .plain-pay .num {
    font-synthesis: none !important;
}


.rcpt .rule,
.rcpt .rule.accent {
    border-color: #000 !important;
}


.rcpt .title,
.rcpt .banner,
.rcpt .pstatus,
.rcpt table.items th {
    letter-spacing: 0 !important;
}

`;
}


/* =========================================================
 * ABSOLUTE IMAGE URL
 * ========================================================= */

function absolute(url) {
    if (!url) {
        return '';
    }

    return /^https?:\/\//i.test(url)
        ? url
        : window.location.origin +
            (
                url.startsWith('/')
                    ? url
                    : `/${url}`
            );
}


/* =========================================================
 * LOOSE DIRECTIVES
 * ========================================================= */

function renderLoose(d) {

    switch (d.kind) {

        case 'logo':

            return `
                <div class="logo">
                    <img
                        src="${esc(
                            absolute(d.url)
                        )}"
                        alt=""
                    >
                </div>
            `;


        case 'rule': {

            const cls = [
                'rule',

                d.weight === 'accent'
                    ? 'accent'
                    : '',

                d.tight
                    ? 'tight'
                    : '',
            ]
                .filter(Boolean)
                .join(' ');


            return `
                <div class="${cls}"></div>
            `;
        }


        case 'text': {

            const body = d.text
                ? esc(d.text)
                : '&nbsp;';


            const cls = [

                d.align === 'center'
                    ? 'center'
                    : '',

                d.bold
                    ? 'b'
                    : '',

                (d.size || 1) > 1
                    ? 'bk'
                    : '',

            ]
                .filter(Boolean)
                .join(' ');


            return `
                <div class="${cls}">
                    ${body}
                </div>
            `;
        }


        case 'row':

            return `
                <div
                    class="row${
                        d.bold
                            ? ' b'
                            : ''
                    }"
                >

                    <span>
                        ${esc(d.left)}
                    </span>

                    <span class="num">
                        ${esc(d.right)}
                    </span>

                </div>
            `;


        case 'qr':

            return `
                <div class="qrtext">
                    ${esc(d.data)}
                </div>
            `;


        case 'feed':

            return '<div class="feed"></div>'
                .repeat(
                    Math.max(
                        1,
                        d.lines || 1
                    )
                );


        case 'cut':

            return '';


        default:

            return '';
    }
}


/* =========================================================
 * TEXT DIRECTIVES
 * ========================================================= */

function textHtml(d) {

    const body = d.text
        ? esc(d.text)
        : '&nbsp;';


    switch (d.style) {

        case 'title':

            return `
                <div class="title">
                    ${body}
                </div>
            `;


        case 'sub':

            return `
                <div class="rsub">
                    ${body}
                </div>
            `;


        case 'banner':

            return `
                <div class="banner">
                    ${body}
                </div>
            `;


        case 'status':

            return `
                <div
                    class="pstatus ${
                        d.tone
                            ? `tone-${d.tone}`
                            : ''
                    }"
                >
                    ${body}
                </div>
            `;


        default: {

            const cls = [

                d.align === 'center'
                    ? 'center'
                    : '',

                d.bold
                    ? 'b'
                    : '',

                (d.size || 1) > 1
                    ? 'bk'
                    : '',

            ]
                .filter(Boolean)
                .join(' ');


            return `
                <div class="${cls}">
                    ${body}
                </div>
            `;
        }
    }
}


/* =========================================================
 * HEADER
 * ========================================================= */

function renderHeader(items) {

    const inner = items
        .map((d) => {

            if (d.kind === 'logo') {

                return `
                    <div class="logo">

                        <img
                            src="${esc(
                                absolute(d.url)
                            )}"
                            alt=""
                        >

                    </div>
                `;
            }


            if (d.kind === 'rule') {

                return `
                    <div
                        class="rule accent"
                    ></div>
                `;
            }


            if (d.kind === 'text') {

                return textHtml(d);
            }


            return '';
        })
        .join('');


    return `
        <div class="head">
            ${inner}
        </div>
    `;
}


/* =========================================================
 * META
 * ========================================================= */

function renderMeta(items) {

    const rows = items
        .filter(
            (d) =>
                d.kind === 'row'
        )
        .map(
            (d) => `
                <div class="row">

                    <span class="ml">
                        ${esc(d.left)}
                    </span>

                    <span
                        class="num${
                            d.bold
                                ? ' b'
                                : ''
                        }"
                    >
                        ${esc(d.right)}
                    </span>

                </div>
            `
        )
        .join('');


    return rows
        ? `
            <div class="info">
                ${rows}
            </div>
        `
        : '';
}


/* =========================================================
 * ITEMS
 *
 * IMPORTANT:
 * Discount column completely removed.
 *
 * Item | Qty | Price | Total
 * ========================================================= */

function renderItems(items) {

    const rows = items
        .map((d) => {

            /*
             * Ignore rules belonging to the item section.
             *
             * The table handles its own separators.
             */
            if (d.kind === 'rule') {
                return '';
            }


            /*
             * Half / descriptive sub-line.
             */
            if (
                d.kind === 'text' &&
                d.sub
            ) {

                return `
                    <tr class="isub${d.component ? ' icomp' : ''}">

                        <td colspan="4">

                            ${esc(
                                String(
                                    d.text
                                ).trim()
                            )}

                        </td>

                    </tr>
                `;
            }


            if (d.kind !== 'row') {
                return '';
            }


            /*
             * Add-on / adjustment row.
             */
            if (d.sub) {

                const negative =
                    d.tone === 'danger'
                        ? ' neg'
                        : '';


                return `
                    <tr class="isub">

                        <td colspan="2">

                            ${esc(
                                String(
                                    d.left
                                ).trim()
                            )}

                        </td>

                        <td
                            colspan="2"
                            class="r"
                        >

                            <span
                                class="${
                                    negative
                                        ? 'neg'
                                        : ''
                                }"
                            >

                                ${esc(
                                    paperMoney(
                                        d.right
                                    )
                                )}

                            </span>

                        </td>

                    </tr>
                `;
            }


            const name =
                d.name ??
                d.left;


            const unit =
                d.unit != null
                    ? paperMoney(
                        d.unit
                    )
                    : '—';


            /*
             * No d.discount used here anymore.
             */
            return `
                <tr>

                    <td>
                        ${esc(name)}
                    </td>


                    <td class="c">

                        ${esc(
                            d.qty ?? ''
                        )}

                    </td>


                    <td class="r">

                        ${esc(unit)}

                    </td>


                    <td class="r b">

                        ${esc(
                            paperMoney(
                                d.price ??
                                d.right
                            )
                        )}

                    </td>

                </tr>
            `;
        })
        .join('');


    /*
     * NO DISC COLUMN.
     */
    const head = `
        <tr>

            <th>
                Item
            </th>

            <th class="c">
                Qty
            </th>

            <th class="r">
                Price
            </th>

            <th class="r">
                Total
            </th>

        </tr>
    `;


    return `
        <table class="items">

            <thead>
                ${head}
            </thead>

            <tbody>
                ${rows}
            </tbody>

        </table>
    `;
}


/* =========================================================
 * TOTALS
 * ========================================================= */

function renderTotals(items) {

    return `
        <div class="totals-wrap">

            <div class="totals-box">

                ${
                    items
                        .filter(
                            (d) =>
                                d.kind === 'row'
                        )
                        .map((d) => {

                            if (d.emphasis) {

                                return `
                                    <div
                                        class="tot-row grand"
                                    >

                                        <span>
                                            ${esc(d.left)}
                                        </span>

                                        <span class="num">

                                            ${esc(
                                                paperMoney(
                                                    d.right
                                                )
                                            )}

                                        </span>

                                    </div>
                                `;
                            }


                            const negative =
                                d.tone === 'danger'
                                    ? ' neg'
                                    : '';


                            return `
                                <div class="tot-row">

                                    <span>
                                        ${esc(d.left)}
                                    </span>

                                    <span
                                        class="num${negative}"
                                    >

                                        ${esc(
                                            negative
                                                ? '- '
                                                : ''
                                        )}

                                        ${esc(
                                            negative
                                                ? paperMoney(d.right).replace(/^-\s*/, '')
                                                : paperMoney(d.right)
                                        )}

                                    </span>

                                </div>
                            `;
                        })
                        .join('')
                }

            </div>

        </div>
    `;
}


/* =========================================================
 * PAYMENTS
 * ========================================================= */

function renderPayments(items) {

    return items
        .filter(
            (d) =>
                d.kind !== 'rule'
        )
        .map((d) => {

            if (d.kind === 'text') {

                if (
                    d.style === 'status'
                ) {
                    return textHtml(d);
                }


                if (
                    d.style === 'box-title'
                ) {
                    return '';
                }


                return `
                    <div
                        class="row${
                            d.bold
                                ? ' b'
                                : ''
                        }"
                    >

                        <span>
                            ${esc(d.text)}
                        </span>

                    </div>
                `;
            }


            if (d.kind !== 'row') {
                return '';
            }


            if (d.sub) {

                return `
                    <div class="plain-pay sub">

                        <span>

                            ${esc(
                                String(
                                    d.left
                                ).trim()
                            )}

                        </span>

                        <span class="num">

                            ${esc(
                                paperMoney(
                                    d.right
                                )
                            )}

                        </span>

                    </div>
                `;
            }


            if (d.emphasis) {

                const cls =
                    d.tone === 'danger'
                        ? ' red-dark'
                        : (
                            d.tone === 'success'
                                ? ' green'
                                : ''
                        );


                return `
                    <div
                        class="plain-pay bordertop"
                    >

                        <span class="bk">
                            ${esc(d.left)}
                        </span>

                        <span
                            class="num${cls}"
                        >

                            ${esc(
                                paperMoney(
                                    d.right
                                )
                            )}

                        </span>

                    </div>
                `;
            }


            return `
                <div class="plain-pay">

                    <span>
                        ${esc(d.left)}
                    </span>

                    <span class="num">

                        ${esc(
                            paperMoney(
                                d.right
                            )
                        )}

                    </span>

                </div>
            `;
        })
        .join('');
}


/* =========================================================
 * CREDIT
 * ========================================================= */

function renderCredit(items) {

    const rows = items
        .filter(
            (d) =>
                d.kind === 'row'
        );


    return `
        <div class="credit-box">

            <div class="credit-grid">

                ${
                    rows
                        .map(
                            (d) => `
                                <div class="credit-col">

                                    <div class="credit-label">
                                        ${esc(d.left)}
                                    </div>

                                    <div class="credit-val">

                                        ${esc(
                                            paperMoney(
                                                d.right
                                            )
                                        )}

                                    </div>

                                </div>
                            `
                        )
                        .join('')
                }

            </div>

        </div>
    `;
}


/* =========================================================
 * FISCAL
 * ========================================================= */

function renderFiscal(items) {

    return items
        .map((d) => {

            if (d.kind === 'rule') {

                return `
                    <div class="rule"></div>
                `;
            }


            if (d.kind === 'qr') {

                return `
                    <div class="qrtext">
                        ${esc(d.data)}
                    </div>
                `;
            }


            if (d.kind === 'text') {

                return `
                    <div class="fiscal">
                        ${esc(d.text)}
                    </div>
                `;
            }


            return '';
        })
        .join('');
}


/* =========================================================
 * FOOTER
 * ========================================================= */

function renderFooter(items) {

    return items
        .map((d) => {

            if (d.kind === 'text' && d.style === 'credit') {

                return d.text
                    ? `<div class="foot-credit">${esc(d.text)}</div>`
                    : '';
            }

            if (d.kind === 'text') {

                return d.text
                    ? `
                        <div class="foot">
                            ${esc(d.text)}
                        </div>
                    `
                    : `
                        <div
                            class="footspace"
                        ></div>
                    `;
            }


            return '';
        })
        .join('');
}


/* =========================================================
 * SECTION GROUPING
 * ========================================================= */

function groupSections(directives) {

    const blocks = [];

    let current = null;


    for (const directive of directives) {

        if (directive.section) {

            if (
                current &&
                current.section === directive.section
            ) {

                current.items.push(
                    directive
                );

            } else {

                current = {
                    section:
                        directive.section,

                    items: [
                        directive,
                    ],
                };


                blocks.push(
                    current
                );
            }

        } else {

            current = null;


            blocks.push({
                section: 'loose',

                items: [
                    directive,
                ],
            });
        }
    }


    return blocks.filter(
        (block) =>
            block.items.length
    );
}


/* =========================================================
 * REMOVE EXTRA RULES AROUND ITEMS TABLE
 * ========================================================= */

function removeItemOuterRules(blocks) {

    return blocks.filter(
        (
            block,
            index
        ) => {

            /*
             * Only inspect loose rule-only blocks.
             */
            if (
                block.section !== 'loose' ||
                block.items.length !== 1 ||
                block.items[0]?.kind !== 'rule'
            ) {
                return true;
            }


            /*
             * Find previous meaningful section.
             */
            let previous = null;

            for (
                let i = index - 1;
                i >= 0;
                i--
            ) {

                if (
                    blocks[i].section !== 'loose' ||
                    blocks[i].items.some(
                        (item) =>
                            item.kind !== 'rule'
                    )
                ) {

                    previous =
                        blocks[i].section;

                    break;
                }
            }


            /*
             * Find next meaningful section.
             */
            let next = null;

            for (
                let i = index + 1;
                i < blocks.length;
                i++
            ) {

                if (
                    blocks[i].section !== 'loose' ||
                    blocks[i].items.some(
                        (item) =>
                            item.kind !== 'rule'
                    )
                ) {

                    next =
                        blocks[i].section;

                    break;
                }
            }


            /*
             * Remove a loose rule immediately
             * before or after the item table.
             */
            if (
                previous === 'items' ||
                next === 'items'
            ) {
                return false;
            }


            return true;
        }
    );
}


/* =========================================================
 * RENDER SECTION
 * ========================================================= */

function renderBlock(block) {

    switch (block.section) {

        case 'header':

            return renderHeader(
                block.items
            );


        case 'meta':

            return renderMeta(
                block.items
            );


        case 'items':

            return renderItems(
                block.items
            );


        case 'totals':

            return renderTotals(
                block.items
            );


        case 'payments':

            return renderPayments(
                block.items
            );


        case 'credit':

            return renderCredit(
                block.items
            );


        case 'fiscal':

            return renderFiscal(
                block.items
            );


        case 'footer':

            return renderFooter(
                block.items
            );


        default:

            return block.items
                .map(renderLoose)
                .join('');
    }
}


/* =========================================================
 * RECEIPT BODY
 * ========================================================= */

export function receiptBody(directives) {

    let blocks =
        groupSections(
            directives || []
        );


    if (!blocks.length) {
        return '';
    }


    /*
     * Remove old loose separator directives
     * surrounding the table.
     */
    blocks =
        removeItemOuterRules(
            blocks
        );


    return `
        <div class="rcpt">

            ${
                blocks
                    .map(renderBlock)
                    .join('')
            }

        </div>
    `;
}


/* =========================================================
 * PRINT DOCUMENT
 * ========================================================= */

function buildDocument(
    directives,
    title
) {

    const body =
        receiptBody(
            directives
        );


    return `
<!doctype html>

<html>

<head>

<meta charset="utf-8">

<title>
    ${esc(title)}
</title>


<style>

@page {
    /* The size is set once the receipt is laid out (fitPageToContent),
       so the page ends where the receipt ends. */
    margin: 0;
}


/* The roll is 80mm but the head prints only part of it (at most
   ~72mm, 576 dots; many printers less, or offset right). Laid out too
   wide, the last few millimetres — invoice numbers, the Total
   column — fell off the paper. So the page stays 80mm and the receipt
   is drawn inside the width set for this branch (printWidthMm). */
html,
body {
    margin: 0;

    padding: 0;

    width: ${printWidthMm()}mm;

    background: #fff;
}


body {
    width: ${printWidthMm()}mm;

    padding:
        3mm
        2mm
        0;

    box-sizing:
        border-box;
}


${receiptCss(
    accentColour()
)}


${thermalPrintCss()}

</style>

</head>


<body>

${body}

</body>


</html>
`;
}


/* =========================================================
 * PRINT RECEIPT
 * ========================================================= */

export function printReceipt(
    directives,
    {
        title = 'Receipt',
    } = {},
) {

    return new Promise(
        (resolve) => {

            if (
                !directives?.length
            ) {

                resolve(false);

                return;
            }


            const frame =
                document.createElement(
                    'iframe'
                );


            frame.setAttribute(
                'aria-hidden',
                'true'
            );


            frame.style.cssText =
                'position:fixed;' +
                'right:0;' +
                'bottom:0;' +
                'width:1px;' +
                'height:1px;' +
                'opacity:0;' +
                'border:0;';


            document.body.appendChild(
                frame
            );


            let settled =
                false;


            const cleanup = () => {

                if (settled) {
                    return;
                }


                settled =
                    true;


                setTimeout(
                    () => {
                        frame.remove();
                    },
                    500
                );


                resolve(true);
            };


            frame.onload =
                async () => {

                    const win =
                        frame.contentWindow;


                    try {

                        await imagesReadyImpl(
                            frame.contentDocument
                        );


                        fitPageToContent(
                            frame.contentDocument
                        );


                        win.onafterprint =
                            cleanup;


                        win.focus();


                        win.print();


                        setTimeout(
                            cleanup,
                            60000
                        );

                    } catch {

                        cleanup();
                    }
                };


            const doc =
                frame.contentDocument ||
                frame.contentWindow.document;


            doc.open();


            doc.write(
                buildDocument(
                    directives,
                    title
                )
            );


            doc.close();
        }
    );
}


/* =========================================================
 * IMAGE READY
 * ========================================================= */

function imagesReadyImpl(doc) {

    const images =
        Array.from(
            doc?.images || []
        )
            .filter(
                (image) =>
                    !image.complete
            );


    if (!images.length) {
        return Promise.resolve();
    }


    return Promise.race([

        Promise.all(

            images.map(
                (image) =>
                    new Promise(
                        (done) => {

                            image.addEventListener(
                                'load',
                                done,
                                {
                                    once: true,
                                }
                            );


                            image.addEventListener(
                                'error',
                                done,
                                {
                                    once: true,
                                }
                            );
                        }
                    )
            )
        ),


        new Promise(
            (done) =>
                setTimeout(
                    done,
                    3000
                )
        ),

    ]);
}


/* =========================================================
 * TEXT PREVIEW
 * ========================================================= */

export function receiptToText(
    directives,
    width = 48
) {

    const pad = (
        left,
        right
    ) => {

        const space =
            width -
            left.length -
            right.length;


        return space < 1
            ? `${left} ${right}`
            : left +
                ' '.repeat(
                    space
                ) +
                right;
    };


    const centre = (text) =>

        ' '.repeat(
            Math.max(
                0,

                Math.floor(
                    (
                        width -
                        text.length
                    ) /
                    2
                )
            )
        ) +
        text;


    return (
        directives || []
    )
        .map((directive) => {

            switch (
                directive.kind
            ) {

                case 'rule':

                    return '-'.repeat(
                        width
                    );


                case 'text':

                    return (
                        directive.align ===
                        'center'
                    )
                        ? centre(
                            directive.text
                        )
                        : directive.text;


                case 'row':

                    return pad(
                        String(
                            directive.left
                        ),

                        String(
                            directive.right
                        )
                    );


                case 'qr':

                    return centre(
                        '[ QR CODE ]'
                    );


                case 'feed':

                    return '\n'.repeat(
                        Math.max(
                            1,
                            directive.lines || 1
                        ) -
                        1
                    );


                default:

                    return '';
            }
        })
        .join('\n');
}


export const imagesReady =
    imagesReadyImpl;
