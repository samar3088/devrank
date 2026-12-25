const PERIODS = { monthly: 'per month', hourly: 'per hour' };

// A code the browser rejects is shown as it is, so one bad job cannot blank a whole list.
function currencySymbol(currency, locale) {
    try {
        return new Intl.NumberFormat(locale, { style: 'currency', currency }).formatToParts(0).find(p => p.type === 'currency').value;
    } catch {
        return `${currency} `;
    }
}

/** One rounded amount, such as ₹25.5 lakh, ₹1.2 crore or $90,000. */
export function formatAmount(amount, currency) {
    const inr = currency === 'INR';
    const text = inr && amount >= 1e7 ? `${+(amount / 1e7).toFixed(2)} crore`
        : inr && amount >= 1e5 ? `${+(amount / 1e5).toFixed(1)} lakh`
        : amount.toLocaleString(inr ? 'en-IN' : 'en-US');
    return currencySymbol(currency, inr ? 'en-IN' : 'en-US') + text;
}

/** A job's pay as text, or null when none was given. Yearly rupees read as lakhs. */
export function formatSalary({ salary_min: min, salary_max: max, salary_currency: currency = 'INR', salary_period: period }) {
    if (!min && !max) return null;

    const lakhs = currency === 'INR' && !PERIODS[period] && (min || max) >= 100000;
    const locale = currency === 'INR' ? 'en-IN' : 'en-US';
    const number = n => (lakhs ? String(+(n / 100000).toFixed(1)) : n.toLocaleString(locale));
    const symbol = currencySymbol(currency, locale);

    const range = min && max ? `${symbol}${number(min)}–${number(max)}`
        : min ? `From ${symbol}${number(min)}`
        : `Up to ${symbol}${number(max)}`;

    return `${range} ${lakhs ? 'LPA' : PERIODS[period] ?? 'per year'}`;
}
