/**
 * Money helpers for the client. The API always speaks integer paisa
 * (1 PKR = 100 paisa); this converts and formats for display.
 */
const DEFAULT_SYMBOL = 'Rs';

export function useMoney(symbol = DEFAULT_SYMBOL) {
    const formatter = new Intl.NumberFormat('en-PK', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

    /** Format integer paisa as a currency string, e.g. 123456 -> "Rs 1,234.56". */
    function format(paisa) {
        const value = Number(paisa || 0) / 100;
        return `${symbol} ${formatter.format(value)}`;
    }

    /** Rupees (number/string) -> integer paisa. */
    function toPaisa(rupees) {
        return Math.round(parseFloat(rupees || 0) * 100);
    }

    /** Integer paisa -> rupees (number). */
    function toRupees(paisa) {
        return Number(paisa || 0) / 100;
    }

    return { format, toPaisa, toRupees, symbol };
}
