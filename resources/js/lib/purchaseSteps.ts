import type { Step } from '@/components/StepProgress.vue';
import { dateTime } from '@/lib/format';
import { t } from '@/lib/i18n';
import type { PurchaseRequestRow, PurchaseStatus } from '@/types/purchase';

/**
 * Where a purchase request stands: asked for → approved → ordered → received into stock (the
 * buyer's receipt puts it into stock at once) → taken out by whoever asked (an issue request of
 * their own, with its job). A rejection stops at the approval step; a cancellation stops where the
 * request was when it was withdrawn. For StepProgress (the request page) and StepDots (the list).
 *
 * endsInStock: asked for by another company of the group, the purchase is done once all of it is
 * in stock (they then ask for it like for any of the stock), so there is no last step.
 */
export function purchaseSteps(
    r: PurchaseRequestRow,
    endsInStock = false,
): { steps: Step[]; current: number; state: 'done' | 'cancelled' | 'active' } {
    const steps: Step[] = [
        { key: 'requested', label: t('purchase_requests.step_requested'), at: r.requested_at ? dateTime(r.requested_at) : null },
        { key: 'decided', label: t('purchase_requests.step_decided'), at: r.decided_at ? dateTime(r.decided_at) : null },
        { key: 'ordered', label: t('purchase_requests.step_ordered'), at: r.ordered_at ? dateTime(r.ordered_at) : null },
        { key: 'stocked', label: t('purchase_requests.step_stocked'), at: r.received_at ? dateTime(r.received_at) : null },
        ...(endsInStock ? [] : [{ key: 'issued', label: t('purchase_requests.step_issued'), at: null }]),
    ];
    const current: Record<PurchaseStatus, number> = {
        pending: 1,
        approved: 2,
        ordered: 3,
        partially_received: 3,
        // received before deliveries went into stock by themselves: still to be put in
        received: 3,
        registered: 4,
        issued: 4,
        completed: 4,
        rejected: 1,
        cancelled: r.ordered_at ? 3 : r.decided_at ? 2 : 1,
    };
    const done = r.status === 'issued' || r.status === 'completed' || (endsInStock && r.status === 'registered');
    const state = done ? 'done' : r.status === 'rejected' || r.status === 'cancelled' ? 'cancelled' : 'active';

    return { steps, current: Math.min(current[r.status], steps.length - 1), state };
}
