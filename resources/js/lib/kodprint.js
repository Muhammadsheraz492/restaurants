import {
    receiptBody,
    receiptCss,
    accentColour,
    thermalPrintCss,
    imagesReady,
    printWidthMm,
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
    /* The page is exactly as wide as the receipt. Declared 80mm, it
       did not match drivers whose paper is really 72mm (POS-80:
       "80 x 3276mm" is 71.9mm), and Chrome cut the right edge. */
    size: ${printWidthMm()}mm auto;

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
        2mm;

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

   Ruled between items: a cook works down this list one line at
   a time, and a hairline is what keeps a four-item ticket from
   reading as one paragraph.
   ========================================================= */

.kot .kitem {
    display: flex;

    /*
     * Not the default stretch: that made the quantity box grow
     * to the full height of the row, so an item with three
     * add-ons got a box four lines tall with the number floating
     * in the middle of it. The box keeps its own size and sits at
     * the top, level with the dish name beside it.
     */
    align-items: flex-start;

    gap: 8px;

    padding:
        6px
        2px;

    border-bottom: 1px dotted #000;

    page-break-inside:
        avoid;

    break-inside:
        avoid;
}


/* The ticket already draws a solid rule after the item list, so
   the last item drops its own — otherwise the two stack up as a
   double line. A :last-of-type is no use here: the rule and the
   footer are divs too, so the last .kitem is not the last div. */
.kot .kitem:not(:has(~ .kitem)) {
    border-bottom: 0;
}


/*
 * The quantity box.
 *
 * This is the single number the kitchen acts on, so it is the
 * biggest thing on the ticket and sits in its own ruled box at
 * the left edge, where the eye lands first. It grows with the
 * number rather than clipping it — "12" and "1.5" both happen —
 * and tabular figures keep a column of boxes the same width.
 */
.kot .kitem .kno {
    flex: none;

    box-sizing: border-box;

    /* A square that grows sideways for "12" or "1.5" but never
       downwards, so every box on the ticket is the same height
       however many add-ons the item carries. */
    min-width: 34px;

    height: 34px;

    display: flex;

    align-items: center;

    justify-content: center;

    padding:
        0
        5px;

    border: var(--line-strong);

    border-radius: 0;

    background: #fff;

    color: var(--ink);

    font-size: var(--fs-lg);

    font-weight: var(--w-bold);

    font-variant-numeric: tabular-nums;

    line-height: 1;
}


.kot .kitem .kbody {
    flex: 1;

    min-width: 0;
}


/*
 * The dish name is set to the same height as the box beside it,
 * so the two read as one line rather than as a heading with a
 * number parked next to it.
 */
.kot .kname {
    display: flex;

    align-items: center;

    min-height: 34px;

    font-size: var(--fs-lg);

    font-weight: var(--w-bold);

    line-height: 1.2;

    word-break: break-word;

    overflow-wrap: anywhere;
}


/*
 * Add-ons.
 *
 * They belong to the dish above, so they are set smaller and
 * tighter than it — at the same size they read as three more
 * dishes, which is what made an item with add-ons take up half
 * the ticket. The "+" hangs in the margin so the names line up
 * with each other rather than with the plus signs.
 */
.kot .mod {
    margin-left: 10px;

    padding-left: 12px;

    text-indent: -12px;

    font-size: var(--fs-sm);

    font-weight: var(--w-text);

    line-height: 1.35;
}


.kot .mod::before {
    content: "+ ";
}


/* A note is an instruction rather than a description, so it keeps
   the add-ons' indent but stays bold — it is the one thing under
   a dish that is allowed to shout. */
.kot .note {
    margin-left: 10px;

    margin-top: 2px;

    padding-left: 12px;

    text-indent: -12px;

    font-size: var(--fs-sm);

    font-weight: var(--w-bold);

    line-height: 1.35;

    text-transform:
        uppercase;
}


.kot .note::before {
    content: "! ";
}


.kot .half {
    margin-left: 10px;

    padding-left: 12px;

    text-indent: -12px;

    font-size: var(--fs-sm);

    font-weight: var(--w-text);

    line-height: 1.35;
}


.kot .half::before {
    content: "• ";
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


    const rows =
        lines
            .map(
                (item) => {

                    const modifiers =
                        (
                            item.modifiers ||
                            []
                        )
                            .map(
                                (modifier) => `
                                    <div class="mod">

                                        ${
                                            modifier.quantity > 1

                                                ? `${modifier.quantity} x `

                                                : ''
                                        }

                                        ${escapeHtml(
                                            modifier.name
                                        )}

                                    </div>
                                `
                            )
                            .join('');


                    const halves =
                        (
                            item.halves ||
                            []
                        )
                            .map(
                                (half) => `
                                    <div class="half">

                                        ${escapeHtml(
                                            half.name
                                        )}

                                    </div>
                                `
                            )
                            .join('');


                    const note =
                        item.notes

                            ? `
                                <div class="note">

                                    ${escapeHtml(
                                        item.notes
                                    )}

                                </div>
                            `

                            : '';


                    /*
                     * The box carries the QUANTITY, not the line number.
                     *
                     * A cook reads this ticket to know how many of a thing to
                     * make; which position it happened to occupy in the order
                     * is of no use to anyone at the pass. With the count in
                     * the box, the name no longer has to repeat it, so the
                     * dish gets the whole line to itself.
                     */
                    return `
                        <div class="kitem">

                            <span class="kno">

                                ${escapeHtml(
                                    kotQty(
                                        item.quantity
                                    )
                                )}

                            </span>


                            <div class="kbody">

                                <div class="kname">

                                    ${escapeHtml(
                                        item.name
                                    )}

                                </div>


                                ${modifiers}


                                ${halves}


                                ${note}

                            </div>

                        </div>
                    `;
                }
            )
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