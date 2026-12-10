import React, { useState } from 'react';
import Dialog from '@/Components/Cyber/Map/Dialog.jsx';
import { Alert, Button, FormField, Input, Segmented, Textarea } from '@/Components/Cyber';

const COMP = { payment: 'Overtime pay', replacement: 'Replacement leave' };
const fmtMinutes = (minutes) => {
    const total = Math.max(0, Math.round(Number(minutes) || 0));
    const hours = Math.floor(total / 60);
    const remainder = total % 60;
    return hours && remainder ? `${hours}h ${remainder}m` : hours ? `${hours}h` : `${remainder}m`;
};

/**
 * The approver confirms hourly or day-based overtime. Day claims may change compensation or credit; hourly claims may only
 * reduce the minutes, and all adjustments require a recorded reason.
 */
export default function OvertimeDecisionDialog({ claim, busy, onConfirm, onClose }) {
    const isHourlyClaim = claim.claim_kind === 'hourly' || claim.claim_type === 'working_day';
    const allowed = claim.claim_type === 'holiday' ? ['payment'] : ['payment', 'replacement'];
    const [compensation, setCompensation] = useState(claim.compensation);
    const [credit, setCredit] = useState(String(claim.day_credit));
    const [minutes, setMinutes] = useState(String(claim.requested_minutes));
    const [reason, setReason] = useState('');
    const changed = Number(credit) !== Number(claim.day_credit);
    const minutesChanged = Number(minutes) !== Number(claim.requested_minutes);
    const validMinutes = Number.isInteger(Number(minutes))
        && Number(minutes) >= 0
        && Number(minutes) <= Number(claim.requested_minutes);
    const ok = isHourlyClaim
        ? validMinutes && (!minutesChanged || reason.trim().length > 0)
        : !changed || reason.trim().length > 0;

    return (
        <Dialog title="Approve overtime claim" onClose={onClose} className="cy-modal cy-modal--narrow">
            <form onSubmit={(e) => {
                e.preventDefault();
                if (!ok) return;
                onConfirm(isHourlyClaim
                    ? { adjusted_minutes: minutesChanged ? Number(minutes) : undefined, adjust_reason: minutesChanged ? reason.trim() : undefined }
                    : { compensation, adjusted_credit: changed ? Number(credit) : undefined, adjust_reason: changed ? reason.trim() : undefined });
            }}>
                <div className="cy-modal__section">
                    {claim.end_time_declared && (
                        <Alert tone="warning" title="No punch-out, end time declared by the employee">
                            {isHourlyClaim ? 'Accept the declared time, or reduce the approved minutes below with a reason.' : 'Accept the declared time, or change the credit below with a reason.'}
                        </Alert>
                    )}
                    {isHourlyClaim ? (
                        <>
                            <Alert tone="info">Requested: {fmtMinutes(claim.requested_minutes)} of working-day overtime. Approve the request or reduce the minutes with a reason.</Alert>
                            <FormField label="Approved overtime minutes" htmlFor="ot-minutes" required>
                                <Input
                                    id="ot-minutes"
                                    type="number"
                                    min="0"
                                    max={claim.requested_minutes}
                                    step="1"
                                    value={minutes}
                                    onChange={(e) => setMinutes(e.target.value)}
                                />
                            </FormField>
                        </>
                    ) : (
                        <>
                            <FormField label="Compensation">
                                {allowed.length > 1
                                    ? <Segmented label="Compensation" value={compensation} onChange={setCompensation} options={allowed.map((c) => ({ value: c, label: COMP[c] }))} />
                                    : <span>{COMP[allowed[0]]} only (holiday work)</span>}
                            </FormField>
                            <FormField label="Credit">
                                <Segmented label="Credit" value={credit} onChange={setCredit} options={[{ value: '1', label: 'Full day' }, { value: '0.5', label: 'Half day' }]} />
                            </FormField>
                        </>
                    )}
                    {(isHourlyClaim ? minutesChanged : changed) && (
                        <FormField label={isHourlyClaim ? 'Why are the minutes changed?' : 'Why is the credit changed?'} htmlFor="ot-adjust" required>
                            <Textarea id="ot-adjust" rows={3} value={reason} onChange={(e) => setReason(e.target.value)} required />
                        </FormField>
                    )}
                </div>
                <div className="cy-modal__foot">
                    <Button color="default" variant="outline" size="sm" onClick={onClose}>Cancel</Button>
                    <Button type="submit" color="success" size="sm" disabled={!ok} loading={busy}>Approve</Button>
                </div>
            </form>
        </Dialog>
    );
}
