import React, { useEffect, useState } from 'react';
import { useQuery } from '@tanstack/react-query';
import Dialog from '@/Components/Cyber/Map/Dialog.jsx';
import { Alert, Badge, Button, DateInput, FormField, Input, Segmented, Textarea } from '@/Components/Cyber';
import AttachmentField from '@/Components/Attachments/AttachmentField';
import { requestJson } from '@/api/client';
import { showToast } from '@/utils/toastUtils';

const DAY_LABEL = { rest_day: 'Rest day', holiday: 'Holiday' };
const COMP = { payment: 'Overtime pay', replacement: 'Replacement leave' };
const fmtDays = (d) => (d === 1 ? '1 day' : `${d} day`);
const fmtMinutes = (minutes) => {
    const total = Math.max(0, Math.round(Number(minutes) || 0));
    const hours = Math.floor(total / 60);
    const remainder = total % 60;
    return hours && remainder ? `${hours}h ${remainder}m` : hours ? `${hours}h` : `${remainder}m`;
};

/**
 * The server decides working-day hourly and rest-day/holiday day-based claims, including eligible amounts, compensation and
 * document requirements. This form checks eligibility before exposing the matching claim fields.
 *
 * `initial` prefills a day from the "worked, not claimed" list: { date }.
 */
export default function OvertimeRequestForm({ open, onOpenChange, onSaved, initial }) {
    const [date, setDate] = useState('');
    const [minutes, setMinutes] = useState('');
    const [compensation, setCompensation] = useState('');
    const [reason, setReason] = useState('');
    const [files, setFiles] = useState([]);
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState({});

    useEffect(() => {
        if (open) {
            setDate(initial?.date ?? ''); setMinutes(''); setCompensation(''); setReason(''); setFiles([]); setErrors({});
        }
    }, [open, initial]);

    const check = useQuery({
        queryKey: ['overtime-check', date],
        enabled: open && !!date,
        queryFn: () => requestJson('get', '/attendance/overtime/check', { params: { date } }),
        retry: false,
    });
    const info = check.data;
    const isHourlyClaim = info?.claim_kind === 'hourly';
    const choices = !isHourlyClaim && info?.eligible && info?.credit > 0 ? info.compensations : [];
    useEffect(() => {
        if (info?.claim_kind === 'hourly') {
            setMinutes(Number(info.eligible_minutes) > 0 ? String(info.eligible_minutes) : '');
            setCompensation('payment');
        } else {
            setMinutes('');
            if (choices.length && !choices.includes(compensation)) setCompensation(choices.length === 1 ? choices[0] : '');
        }
    }, [info]); // eslint-disable-line react-hooks/exhaustive-deps

    if (!open) return null;
    const close = () => onOpenChange(false);
    const rules = info?.rules ?? {};
    const requestedMinutes = Number(minutes);
    const validHourlyMinutes = Number.isInteger(requestedMinutes)
        && requestedMinutes >= Number(rules.min_block_minutes)
        && requestedMinutes <= Number(info?.eligible_minutes)
        && requestedMinutes % Number(rules.rounding_minutes) === 0;
    const documentRequired = !isHourlyClaim || rules.document_required !== false;
    const canSubmit = !check.isFetching && (isHourlyClaim
        ? info?.eligible && validHourlyMinutes && (!documentRequired || files.length > 0)
        : info?.eligible && info.credit > 0 && compensation && files.length > 0);

    const save = async (e) => {
        e.preventDefault();
        setSaving(true); setErrors({});
        try {
            await requestJson('post', '/attendance/overtime', {
                data: {
                    date,
                    compensation: isHourlyClaim ? 'payment' : compensation,
                    ...(isHourlyClaim ? { minutes: requestedMinutes } : {}),
                    reason: reason.trim() || undefined,
                    attachment_tokens: files.map((f) => f.token),
                },
            });
            showToast.success('Overtime claim submitted.');
            onSaved?.();
            close();
        } catch (err) {
            setErrors(err?.errors && typeof err.errors === 'object' ? Object.fromEntries(Object.entries(err.errors).map(([k, v]) => [k, Array.isArray(v) ? v[0] : v])) : {});
            showToast.error(err?.message || 'Failed to submit the claim.');
        } finally {
            setSaving(false);
        }
    };

    return (
        <Dialog title="Claim overtime" onClose={close} className="cy-modal">
            <form onSubmit={save}>
                <div className="cy-modal__section">
                    <FormField label="Date worked" htmlFor="ot-date" required error={errors.date}>
                        <DateInput id="ot-date" mode="date" value={date} onChange={setDate} max={new Date().toISOString().slice(0, 10)} />
                    </FormField>
                    {check.isFetching && <p className="cy-row__sub">Checking the day…</p>}
                    {info && !check.isFetching && (
                        isHourlyClaim
                            ? <Alert tone={Number(info.eligible_minutes) > 0 ? 'info' : 'warning'}>
                                {Number(info.eligible_minutes) > 0
                                    ? `Up to ${fmtMinutes(info.eligible_minutes)} of hourly overtime can be claimed.`
                                    : info.message}
                            </Alert>
                            : info.eligible
                                ? <Alert tone="info" title={`${DAY_LABEL[info.day_type] ?? 'Day'}${info.holiday_on_rest_day ? ' (holiday on your rest day)' : ''}`}>
                                    {info.credit > 0 ? `You worked ${Math.floor(info.worked_minutes / 60)}h ${info.worked_minutes % 60}m: ${fmtDays(info.credit)} can be claimed.` : info.message}
                                </Alert>
                                : <Alert tone="warning">{info.message}</Alert>
                    )}
                    {isHourlyClaim && Number(info?.eligible_minutes) > 0 && (
                        <FormField label="Overtime minutes to claim" htmlFor="ot-minutes" required error={errors.minutes}>
                            <Input
                                id="ot-minutes"
                                type="number"
                                min={rules.min_block_minutes}
                                max={info.eligible_minutes}
                                step={rules.rounding_minutes}
                                value={minutes}
                                onChange={(e) => setMinutes(e.target.value)}
                            />
                        </FormField>
                    )}
                    {choices.length > 0 && (
                        <FormField label="Compensation" error={errors.compensation}>
                            {choices.length > 1
                                ? <Segmented label="Compensation" value={compensation} onChange={setCompensation} options={choices.map((c) => ({ value: c, label: COMP[c] }))} />
                                : <Badge soft color="secondary">{COMP[choices[0]]} only</Badge>}
                        </FormField>
                    )}
                    <FormField label="Note (optional)" htmlFor="ot-reason">
                        <Textarea id="ot-reason" value={reason} onChange={(e) => setReason(e.target.value)} rows={2} maxLength={500} />
                    </FormField>
                    <AttachmentField value={files} onChange={setFiles} required={documentRequired} label="Application image or document" error={errors.attachments?.[0] ?? errors.attachments} />
                </div>
                <div className="cy-modal__foot">
                    <Button color="default" variant="outline" size="sm" onClick={close} disabled={saving}>Cancel</Button>
                    <Button type="submit" size="sm" disabled={!canSubmit} loading={saving}>Submit claim</Button>
                </div>
            </form>
        </Dialog>
    );
}
