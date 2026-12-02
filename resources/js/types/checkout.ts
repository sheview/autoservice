import type { PartsApproval } from '@/components/PartsApprovals.vue';

export type CheckoutRequestStatus = 'draft' | 'pending' | 'approved' | 'partial' | 'fulfilled' | 'closed' | 'rejected' | 'cancelled';

export type CheckoutLineStatus = 'pending' | 'approved' | 'partial' | 'fulfilled' | 'backordered' | 'rejected' | 'cancelled';

// The request a line belongs to, on the line tabs and the asset/part page panel.
export interface CheckoutLineRequestRef {
    ulid: string;
    request_no: string;
    status: CheckoutRequestStatus;
    borrower_name: string;
    requester_name: string | null;
    needed_by: string | null;
}

// One line of an issue/loan request (App\Modules\Asset\Support\RequestRow::item).
export interface CheckoutLineRow {
    id: number;
    item_type: 'asset' | 'part';
    asset_id: number | null;
    part_id: number | null;
    item_code: string | null;
    item_name: string;
    unit: string | null;
    checkout_type: 'issue' | 'loan';
    qty_requested: number;
    qty_approved: number | null;
    qty_fulfilled: number;
    qty_returned: number;
    status: CheckoutLineStatus;
    return_condition: string | null;
    returned_by_name: string | null;
    reject_reason: string | null;
    note: string | null;
    asset_ulid: string | null;
    due_return_date: string | null;
    returned_at: string | null;
    // Approved but not handed out yet / handed out and not back yet.
    remaining: number;
    outstanding: number;
    overdue: boolean;
    // Parts only: stock on hand now.
    on_hand: number | null;
    // The purchase request it waits for, or that bought what it hands out.
    purchase_request_id: number | null;
    purchase_request: { ulid: string; pr_no: string; status: string } | null;
    // What it is for (ItemPurpose), for whom and on which job; the broken unit it replaces.
    purpose: string | null;
    purpose_other: string | null;
    purpose_label: string | null;
    for_internal: boolean;
    customer_name: string | null;
    contract_id: number | null;
    contract: { id: number; contract_no: string; title: string } | null;
    ticket_id: number | null;
    ticket: CheckoutTicketOption | null;
    replaced_serial: string | null;
    replaced_photo_id: number | null;
    replaced_photo_url: string | null;
    // The request page: each hand-out of this line.
    // received_at: the receiver confirmed it; receipt_issue: they said it was short / never came.
    fulfillments?: {
        id: number;
        qty: number;
        by: string | null;
        at: string | null;
        received_at: string | null;
        received_by: string | null;
        receipt_issue: string | null;
    }[];
    // The request page, parts: handed out by choosing pieces (serial numbers), and those out / taken back.
    track_serial?: boolean;
    serials?: {
        out: { unit_id: number; serial: string; at: string }[];
        returned: { unit_id: number; serial: string; reason: string | null; by: string | null; at: string }[];
        revisions: number;
    } | null;
    // The line tabs and the asset/part page panel.
    request?: CheckoutLineRequestRef;
}

// An issue/loan request with its lines (App\Modules\Asset\Support\RequestRow::of).
export interface CheckoutRequestRow {
    ulid: string;
    request_no: string;
    status: CheckoutRequestStatus;
    requester_id: number | null;
    requester_name: string | null;
    borrower_user_id: number | null;
    borrower_name: string;
    borrower_department: string | null;
    borrower_phone: string | null;
    ticket_id: number | null;
    contract_id: number | null;
    purpose: string | null;
    approved_by_name: string | null;
    auto_approved: boolean;
    reject_reason: string | null;
    needed_by: string | null;
    requested_at: string | null;
    submitted_at: string | null;
    approved_at: string | null;
    closed_at: string | null;
    items: CheckoutLineRow[];
    // The paper job sheets attached (PDF or photo), when there is no ticket in the system (request and draft pages).
    work_orders?: { id: number; name: string; mime: string; size: number; url: string }[];
    // The customers' approvals of parts to change on the jobs it is for (request page).
    parts_approvals?: PartsApproval[];
    // The request page.
    ticket?: CheckoutTicketOption | null;
    contract?: { id: number; contract_no: string; title: string } | null;
}

// An open ticket a request can be for (Service module: TicketsForCheckout).
export interface CheckoutTicketOption {
    id: number;
    ulid: string;
    ticket_no: string;
    title: string;
    customer_id: number | null;
    // A request opened from the ticket starts with these: its project, its assignee as the borrower,
    // and its device's serial as the unit replaced.
    contract_id?: number | null;
    assignee_id?: number | null;
    device_serial?: string | null;
    // The customer pays for parts on this job and has not approved a change yet.
    needs_parts_approval?: boolean;
}

// An asset or a part offered by the line picker (CheckoutRequestController::assetOption / partOption).
export interface CheckoutItemOption {
    item_type: 'asset' | 'part';
    asset_id: number | null;
    asset_ulid: string | null;
    part_id: number | null;
    code: string | null;
    name: string;
    detail: string | null;
    unit: string | null;
    // Asked for by quantity (a lot asset or a part); otherwise one.
    lot: boolean;
    available: number;
    // The main photo, small (null: none, or the user may not open it).
    photo: string | null;
    // Its category, in the item search (asset categories are shared with parts).
    category?: string | null;
}

// The issue/loan panel on an asset or part page.
export interface ItemRequestsPanelData {
    lines: (CheckoutLineRow & { request: CheckoutLineRequestRef })[];
    available: boolean;
    available_quantity: number;
    quantity: number;
    unit: string | null;
    can: { create: boolean };
}
