import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';

const source = readFileSync(
    new URL('../../resources/views/role/partials/calendar.blade.php', import.meta.url),
    'utf8',
);
const methods = ['getEventDate', 'getEventDisplayDate', 'formatMobileDate', 'getDaySuffix']
    .map(name => {
        const method = source.match(new RegExp(`        ${name}\\([^)]*\\) \\{[\\s\\S]*?\\n        \\}`));
        assert.ok(method, `Calendar method ${name} was not found`);
        return method[0];
    });
const calendar = Function(`return ({${methods.join(',')}})`)();

test('calendar labels preserve occurrence dates in different browser timezones', () => {
    const originalTimezone = process.env.TZ;
    try {
        for (const timezone of ['UTC', 'America/New_York', 'America/Los_Angeles', 'Asia/Tokyo']) {
            process.env.TZ = timezone;
            for (const [date, label] of [
                ['2026-12-14', 'Dec 14th'],
                ['2027-01-01', 'Jan 1st'],
                ['2028-02-29', 'Feb 29th'],
            ]) {
                assert.equal(calendar.formatMobileDate(date), label, timezone);
                assert.equal(calendar.getEventDisplayDate({
                    starts_at: `${date} 23:00:00`,
                    local_date: date,
                }), label, timezone);
            }
        }
    } finally {
        if (originalTimezone === undefined) {
            delete process.env.TZ;
        } else {
            process.env.TZ = originalTimezone;
        }
    }
});
