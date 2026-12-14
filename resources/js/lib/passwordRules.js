import axios from 'axios';
import { reactive } from 'vue';

/**
 * The password rule (SEC-005), as the person types. It mirrors the server's
 * Password::defaults() in AppServiceProvider — keep the two in step. The
 * server also refuses a password found in a known data breach; that part is
 * asked of the server (checkBreach) once the rest is met.
 */
export const PASSWORD_RULES = [
    { key: 'length', short: '8+ characters', label: 'At least 8 characters', test: (value) => value.length >= 8 },
    { key: 'upper', short: 'Uppercase A–Z', label: 'An uppercase letter (A–Z)', test: (value) => /\p{Lu}/u.test(value) },
    { key: 'lower', short: 'Lowercase a–z', label: 'A lowercase letter (a–z)', test: (value) => /\p{Ll}/u.test(value) },
    { key: 'number', short: 'Number 0–9', label: 'A number (0–9)', test: (value) => /\p{N}/u.test(value) },
    { key: 'symbol', short: 'Symbol ! @ #', label: 'A symbol (e.g. ! @ # $ %)', test: (value) => /[\p{Z}\p{S}\p{P}]/u.test(value) },
];

/**
 * What the server said about each password asked so far: true when it is in a
 * known breach, false when it is not, 'checking' while the answer is on its
 * way. Reactive, so every form's Save button follows the answer.
 */
const breaches = reactive(new Map());

const meetsRules = (password) => PASSWORD_RULES.every((rule) => rule.test(password));

/** Ask the server whether this password has appeared in a data breach. */
export async function checkBreach(value) {
    const password = String(value || '');
    if (!meetsRules(password) || breaches.has(password)) return;

    breaches.set(password, 'checking');
    try {
        const { data } = await axios.post('/api/password/check', { password }, { headers: { Accept: 'application/json' } });
        breaches.set(password, !!data.breached);
    } catch {
        // Could not ask (offline, rate limited): forget it so it is asked
        // again; the server still checks on save.
        breaches.delete(password);
    }
}

/** true · false · 'checking' · undefined (not asked yet). */
export const breachStatus = (value) => breaches.get(String(value || ''));

/**
 * Whether a password meets every rule and is not known to be breached — what
 * the forms require to save.
 */
export const isStrongPassword = (value) => {
    const password = String(value || '');

    return meetsRules(password) && breaches.get(password) !== true && breaches.get(password) !== 'checking';
};

/** Each rule with whether the password meets it, plus an overall strength. */
export function checkPassword(value) {
    const password = String(value || '');
    const rules = PASSWORD_RULES.map((rule) => ({ ...rule, met: rule.test(password) }));
    const met = rules.filter((rule) => rule.met).length;
    const breached = met === rules.length && breaches.get(password) === true;

    // 0 empty · 1 weak · 2 fair · 3 good · 4 strong (all rules, and longer).
    // A breached password is weak however it is made up.
    let score = 0;
    if (password) {
        if (met <= 2 || breached) score = 1;
        else if (met <= 4) score = 2;
        else score = password.length >= 12 ? 4 : 3;
    }

    return {
        rules,
        valid: met === rules.length && !breached,
        breached,
        checking: met === rules.length && breaches.get(password) === 'checking',
        score,
        label: breached ? 'Breached' : ['', 'Weak', 'Fair', 'Good', 'Strong'][score],
        // Which kinds of character the person has used so far.
        used: rules.filter((rule) => rule.key !== 'length' && rule.met).map((rule) => rule.key),
    };
}
