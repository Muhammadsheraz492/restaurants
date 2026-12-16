import {
    receiptBody,
    receiptCss,
    accentColour,
    thermalPrintCss,
    imagesReady,
    printWidthMm,
    fitPageToContent,
} from "@/lib/print";


/* =========================================================
 * HTML ESCAPE
 * ========================================================= */

function escapeHtml(value) {

    return String(value ?? '')
        .replaceAll(
            '&',
            '&amp;'
        )
        .replaceAll(
            '<',
            '&lt;'
        )
        .replaceAll(
            '>',
            '&gt;'
        )
        .replaceAll(
            '"',
            '&quot;'
        );
}


/* =========================================================
 * QUANTITY FOR THE BOX
 * ========================================================= */

/**
 * The count a cook reads off the ticket.
 *
 * Quantities arrive from the API as decimals, because a line can
 * be sold by weight — 2 comes through as "2.000". Printing that
 * in a box two characters wide is both ugly and slower to read,
 * so a whole number loses its zeros and a real fraction keeps
 * only the digits it needs.
 */
function kotQty(value) {

    const number = Number(value);


    if (!Number.isFinite(number)) {
        return String(value ?? '');
    }


    return Number.isInteger(number)
        ? String(number)
        : String(
            Number(
                number.toFixed(3)
            )
        );
}


/* =========================================================
 * PRINT CSS
 * ========================================================= */

function combinedCss() {

    const accent =
        accentColour();


    return `

@page {
    /* Sized to the slip once it is laid out (fitPageToContent). */
    margin: 0;
}


/* Drawn inside the width the branch's printer can reach, so nothing
   runs off the right edge of the slip (see printWidthMm in print.js). */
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


/* =========================================================
   KITCHEN TICKET
   ========================================================= */

.kot {
    /* Same type scale as the customer receipt, so the two never
       drift apart. Regular weight set large reads cleanly off a
       thermal head; 900 everywhere just fills the glyphs in. The
       kitchen reads this across a pass, so it runs a step bigger
       than the receipt does. */
    --fs-xs: 12px;
    --fs-sm: 13px;
    --fs-md: 15px;
    --fs-lg: 18px;
    --fs-xl: 22px;

    --w-text: 400;
    --w-bold: 700;

    --ink: #000;
    --line: 1px solid #000;
    --line-strong: 2px solid #000;

    width: 100%;

    box-sizing:
        border-box;

    font-family:
        Arial,
        Helvetica,
        sans-serif;

    font-size: var(--fs-md);

    font-weight: var(--w-text);

    line-height: 1.3;

    color: var(--ink);
}


.kot,
.kot * {
    color: var(--ink);

    text-shadow: none;

    filter: none;

    /* A thermal head has one dot size, so a smoothed edge prints
       as a gap rather than as a lighter grey. */
    -webkit-font-smoothing: none;

    font-smooth: never;
}


.kot .center {
    text-align: center;
}


.kot .b {
    font-weight: var(--w-bold);
}


/* =========================================================
   KITCHEN HEADER
   ========================================================= */

.kot .logo {
    display: block;

    margin:
        0
        auto
        3mm;

    max-width: 100%;

    max-height: 22mm;

    object-fit: contain;
}


.kot .name {
    margin:
        2px
        0;

    text-align: center;

    font-size: var(--fs-xl);

    font-weight: var(--w-bold);

    line-height: 1.15;

    letter-spacing: 0;
}


.kot .rsub {
    margin-top: 3px;

    text-align: center;

    font-size: var(--fs-md);

    font-weight: var(--w-text);

    line-height: 1.3;
}


.kot .small {
    font-size: var(--fs-sm);

    font-weight: var(--w-text);
}


/* =========================================================
   KITCHEN RULES
   ========================================================= */

.kot .rule {
    border: 0;

    border-top: var(--line);

    margin:
        6px
        0;
}


.kot .rule.accent {
    border: 0;

    border-top: var(--line-strong);

    margin:
        8px
        0;
}


/* =========================================================
   KITCHEN STATION

   The one thing that has to be legible from across the pass.
   ========================================================= */

.kot .station {
    margin:
        8px
        0;

    padding:
        6px;

    border: var(--line-strong);

    background: #fff;

    color: var(--ink);

    text-align: center;

    font-size: var(--fs-lg);

    font-weight: var(--w-bold);

    line-height: 1.2;

    letter-spacing: 1px;

    text-transform: uppercase;
}


/* =========================================================
   ORDER META
   ========================================================= */

.kot .mrow {
    display: flex;

    justify-content:
        space-between;

    align-items:
        baseline;

    gap: 10px;

    padding:
        2px
        0;

    font-size: var(--fs-md);

    font-weight: var(--w-bold);
}


/* The label is the quiet half; the value beside it is what the
   line is actually carrying. */
.kot .mrow .ml {
    font-size: var(--fs-sm);

    font-weight: var(--w-text);

    letter-spacing: 0;

    text-transform:
        uppercase;
}


/* =========================================================
   KITCHEN ITEMS

   The receipt's item table — Item on the left, Qty on the right,
   a solid rule under the heading and a dashed one between items —
   without its Price and Total columns. Deal parts, add-ons and
   notes sit under their item, smaller, as on the receipt.
   ========================================================= */

.kot .khead {
    display: flex;

    justify-content: space-between;

    /* The ticket already draws a rule above the list; this is the
       receipt's second rule, under the labels. */
    border-bottom: var(--line);

    padding: 0 2px 6px;

    font-size: var(--fs-sm);

    font-weight: var(--w-bold);

    line-height: 1.2;
}


.kot .kitem {
    padding: 6px 2px 5px;

    border-bottom: 1px dashed #000;

    page-break-inside: avoid;

    break-inside: avoid;
}


/* The ticket draws a solid rule after the list; the last item
   drops its own so the two do not stack. */
.kot .kitem:not(:has(~ .kitem)) {
    border-bottom: 0;
}


.kot .kline {
    display: flex;

    align-items: flex-start;

    justify-content: space-between;

    gap: 8px;
}


/* Set exactly as the receipt's item cell. */
.kot .kname {
    flex: 1;

    min-width: 0;

    font-size: var(--fs-md);

    font-weight: var(--w-text);

    line-height: 1.3;

    word-break: break-word;

    overflow-wrap: anywhere;
}


.kot .kqty {
    flex: none;

    min-width: 26px;

    text-align: right;

    font-size: var(--fs-md);

    font-weight: var(--w-text);

    font-variant-numeric: tabular-nums;

    line-height: 1.3;
}


/* Deal parts, halves and add-ons, as the receipt's sub-rows:
   "- Margherita Pizza (Medium)". */
.kot .ksub {
    padding: 1px 0 0 10px;

    font-size: var(--fs-sm);

    font-weight: var(--w-text);

    line-height: 1.25;
}


/* An add-on or note belonging to a deal part, one step further in. */
.kot .kin {
    padding-left: 20px;
}


/* A note is an instruction, so it is the one line under a dish that
   is allowed to stand out. */
.kot .knote {
    padding: 1px 0 0 10px;

    font-size: var(--fs-sm);

    font-weight: var(--w-bold);

    text-transform: uppercase;

    line-height: 1.25;
}


.kot .knote::before {
    content: "! ";
}


.kot .tnote {
    margin-top: 6px;

    font-size: var(--fs-md);

    font-weight: var(--w-bold);

    text-transform:
        uppercase;
}


/* No rule of its own — the ticket draws one just above it. */
.kot .foot {
    margin-top: 8px;

    text-align: center;

    font-size: var(--fs-sm);

    font-weight: var(--w-text);

    letter-spacing: 0;

    text-transform:
        uppercase;
}


/* =========================================================
   CUSTOMER RECEIPT CSS
   ========================================================= */

${receiptCss(accent)}


${thermalPrintCss()}


/* =========================================================
   PAGE BREAK
   ========================================================= */

.pagebreak {
    break-after: page;

    page-break-after:
        always;
}

`;
}


/* =========================================================
 * ABSOLUTE URL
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
 * KITCHEN HEADER
 * ========================================================= */

function headerBlock(header) {

    if (!header) {
        return '';
    }


    const rows = [];


    if (header.logo_url) {

        rows.push(
            `
            <img
                class="logo"
                src="${escapeHtml(
                    absolute(
                        header.logo_url
                    )
                )}"
                alt=""
            >
            `
        );
    }


    if (header.business) {

        rows.push(
            `
            <div class="name">

                ${escapeHtml(
                    header.business
                )}

            </div>
            `
        );
    }


    if (header.branch) {

        rows.push(
            `
            <div class="rsub">

                ${escapeHtml(
                    header.branch
                )}

            </div>
            `
        );
    }


    if (header.address) {

        rows.push(
            `
            <div class="rsub">

                ${escapeHtml(
                    header.address
                )}

            </div>
            `
        );
    }


    if (header.phone) {

        rows.push(
            `
            <div class="rsub">

                ${escapeHtml(
                    header.phone
                )}

            </div>
            `
        );
    }


    return rows.length

        ? `
            ${rows.join('')}

            <div
                class="rule accent"
            ></div>
        `

        : '';
}


/* =========================================================
 * BUILD KOT
 * ========================================================= */

export function buildKotBody(
    order,
    round = null,
    header = null
) {

    const lines =
        (
            order?.items ||
            []
        )
            .filter(
                (item) =>

                    item.fired_at &&

                    !item.is_voided &&

                    (
                        round == null ||

                        (
                            item.fired_round ||
                            1
                        ) === round
                    )
            );


    if (!lines.length) {
        return '';
    }


    /*
     * Laid out like the receipt's item table (Item | Qty), without its
     * Price and Total columns: the kitchen never sees money. A deal is
     * several order lines sharing a combo_line_key, each named
     * "Deal · Part"; it prints as ONE row (the deal and how many) with
     * its parts listed under it, as the receipt does.
     */
    const entries = [];
    const dealAt = {};
    for (const item of lines) {
        const key = item.combo_line_key;
        if (!key) {
            entries.push(item);
            continue;
        }
        if (dealAt[key] === undefined) {
            dealAt[key] = entries.length;
            entries.push({ deal: true, parts: [] });
        }
        entries[dealAt[key]].parts.push(item);
    }

    const splitName = (name) => {
        const text = String(name || '');
        const at = text.indexOf(' · ');
        return at === -1 ? [null, text] : [text.slice(0, at), text.slice(at + 3)];
    };

    const modLines = (item, indent = false) =>
        (item.modifiers || [])
            .map((m) => `<div class="ksub${indent ? ' kin' : ''}">+ ${m.quantity > 1 ? `${m.quantity} x ` : ''}${escapeHtml(m.name)}</div>`)
            .join('');

    const noteLine = (item, indent = false) =>
        item.notes ? `<div class="knote${indent ? ' kin' : ''}">${escapeHtml(item.notes)}</div>` : '';

    const row = (name, qty, under) => `
        <div class="kitem">
            <div class="kline">
                <span class="kname">${escapeHtml(name)}</span>
                <span class="kqty">${escapeHtml(kotQty(qty))}</span>
            </div>
            ${under}
        </div>
    `;

    const rows =
        `<div class="khead"><span>Item</span><span>Qty</span></div>` +
        entries
            .map((entry) => {
                if (entry.deal) {
                    const first = entry.parts[0];
                    const dealName = splitName(first.name)[0] || 'Deal';
                    const count = Math.max(1, first.deal_quantity || 1);

                    const parts = entry.parts
                        .map((part) => {
                            // Per deal, as the receipt lists it: "2 x Shawarma
                            // Duo" still reads "- 2 x Chicken Shawarma" under it.
                            const each = Math.floor(part.quantity / count) || part.quantity;
                            return `<div class="ksub">- ${each > 1 ? `${escapeHtml(kotQty(each))} x ` : ''}${escapeHtml(splitName(part.name)[1])}</div>`
                                + modLines(part, true)
                                + noteLine(part, true);
                        })
                        .join('');

                    return row(dealName, count, parts);
                }

                const halves = (entry.halves || [])
                    .map((h) => `<div class="ksub">- ${escapeHtml(h.name)}</div>`)
                    .join('');

                return row(entry.name, entry.quantity, halves + modLines(entry) + noteLine(entry));
            })
            .join('');


    const where =
        order.table_label

            ? `Table ${order.table_label}`

            : (
                order.order_type ||
                'dine_in'
            )
                .replace(
                    '_',
                    '-'
                );


    const time =
        new Date()
            .toLocaleTimeString(
                [],
                {
                    hour:
                        '2-digit',

                    minute:
                        '2-digit',

                    hour12:
                        true,
                }
            );


    const roundLabel =
        round

            ? `Round ${round}`

            : 'Full order';


    return `

<div class="kot">


    ${headerBlock(
        header
    )}


    <div class="station">

        ${escapeHtml(
            'Kitchen'
        )}

    </div>


    <div class="mrow">

        <span class="ml">
            Order
        </span>


        <span>

            #${escapeHtml(
                order.order_number
            )}

        </span>

    </div>


    <div class="mrow">

        <span class="ml">
            Round
        </span>


        <span>

            ${escapeHtml(
                roundLabel
            )}

        </span>

    </div>


    <div class="mrow">

        <span class="ml">

            Where / Time

        </span>


        <span>

            ${escapeHtml(
                where
            )}

            ·

            ${escapeHtml(
                time
            )}

        </span>

    </div>


    <div
        class="rule"
    ></div>


    ${rows}


    <div
        class="rule"
    ></div>


    <div class="foot">

        End of ticket

        ·

        #${escapeHtml(
            order.order_number
        )}

    </div>


</div>
`;
}


/* =========================================================
 * PRINT PAGES
 * ========================================================= */

function printPages(
    pages,
    title
) {

    return new Promise(
        (resolve) => {

            if (!pages.length) {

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
                    1000
                );


                resolve(true);
            };


            frame.onload =
                async () => {

                    const win =
                        frame.contentWindow;


                    try {

                        await imagesReady(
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


            const body =
                pages.join(
                    '<div class="pagebreak"></div>'
                );


            const doc =
                frame.contentDocument ||
                frame.contentWindow.document;


            doc.open();


            doc.write(`
<!doctype html>

<html>

<head>

<meta charset="utf-8">

<title>

    ${escapeHtml(
        title
    )}

</title>


<style>

${combinedCss()}

</style>

</head>


<body>

${body}

</body>


</html>
`);


            doc.close();
        }
    );
}


/* =========================================================
 * KITCHEN ONLY
 * ========================================================= */

export function printKitchenTicket(
    order,
    round = null,
    {
        title =
            'Kitchen Order Ticket',

        copies = 1,

        header = null,

    } = {},
) {

    const kot =
        buildKotBody(
            order,
            round,
            header
        );


    if (!kot) {

        return Promise.resolve(
            false
        );
    }


    return printPages(

        Array(
            copies
        ).fill(
            kot
        ),

        title
    );
}


/* =========================================================
 * KITCHEN + RECEIPT
 * ========================================================= */

export function printKitchenAndReceipt(
    order,
    round,
    receiptDirectives,
    {
        title =
            'KOT + Receipt',

        copies = 1,

        header = null,

    } = {},
) {

    const pages = [];


    const kot =
        buildKotBody(
            order,
            round,
            header
        );


    if (kot) {

        pages.push(
            ...Array(
                copies
            ).fill(
                kot
            )
        );
    }


    const receipt =
        receiptBody(
            receiptDirectives
        );


    if (receipt) {

        pages.push(
            receipt
        );
    }


    if (!pages.length) {

        return Promise.resolve(
            false
        );
    }


    return printPages(
        pages,
        title
    );
}