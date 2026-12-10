import React from 'react';
import { useQuery } from '@tanstack/react-query';
import dayjs from 'dayjs';
import { Badge, Button } from '@/Components/Cyber';
import { requestJson } from '@/api/client';

const TYPE = { rest_day: 'Rest day', holiday: 'Holiday', working_day: 'Working day' };
const fmtMinutes = (minutes) => {
    const total = Math.max(0, Math.round(Number(minutes) || 0));
    const hours = Math.floor(total / 60);
    const remainder = total % 60;
    return hours && remainder ? `${hours}h ${remainder}m` : hours ? `${hours}h` : `${remainder}m`;
};

/**
 * "Overtime worked, not claimed": eligible hourly working-day overtime and day-based rest-day/holiday work. A day with a
 * Each row has a one-tap "Apply" that opens the claim form prefilled with the date.
 */
export default function UnclaimedOvertime({ onApply }) {
    const q = useQuery({ queryKey: ['overtime-unclaimed'], queryFn: () => requestJson('get', '/attendance/overtime/unclaimed') });
    const rows = Array.isArray(q.data) ? q.data : [];
    if (q.isLoading) return <div className="dl-empty"><span className="cy-row__sub">Loading…</span></div>;
    if (!rows.length) return <div className="dl-empty"><span className="cy-row__sub">Nothing to claim: no unclaimed overtime work found.</span></div>;

    return (
        <ul className="dl-list" aria-label="Overtime worked, not claimed">
            {rows.map((r) => (
                <li key={r.date} className="dl-list__row">
                    <div className="cy-row">
                        <div>
                            <span className="cy-row__title">{dayjs(r.date).format('ddd, DD MMM YYYY')}</span>
                            <span className="cy-row__sub">
                                {r.punch_out_missing
                                    ? 'Final punch-out missing: correct your attendance before claiming.'
                                    : r.claim_kind === 'hourly' || r.day_type === 'working_day'
                                        ? `Working day · ${fmtMinutes(r.eligible_minutes)} hourly overtime available`
                                        : `${TYPE[r.day_type]}${r.holiday_on_rest_day ? ' (holiday on your rest day)' : ''} · ${r.credit === 1 ? '1 day' : `${r.credit} day`} to claim`}
                            </span>
                        </div>
                        <span className="cy-actions">
                            {r.punch_out_missing
                                ? <Badge soft color="warning">No punch-out</Badge>
                                : <Button size="sm" onClick={() => onApply?.({ date: r.date })}>Apply for overtime</Button>}
                        </span>
                    </div>
                </li>
            ))}
        </ul>
    );
}
