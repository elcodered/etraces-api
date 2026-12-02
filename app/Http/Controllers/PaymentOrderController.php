<?php

namespace App\Http\Controllers;

use App\Http\Resources\PaymentOrderResource;
use App\Models\FranchiseApplication;
use App\Models\PaymentOrder;
use App\Models\User;
use App\Services\PaymentOrderService as Orders;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PaymentOrderController extends Controller
{
    private function authorizeOrder(Request $request, PaymentOrder $order, bool $ownerOnly = false): void
    {
        $actor = $request->user();
        abort_unless($actor->status === 'approved' && (($actor->hasAccessRole('client') && $order->user_id === $actor->id) || (! $ownerOnly && Orders::staff($actor))), 403);
    }

    private function file(Request $request, string $key, PaymentOrder $order): array
    {
        $upload = $request->file($key);
        $path = $upload->store('payment-orders/'.$order->id, 'local');
        abort_unless($path, 500, 'Unable to store the document.');

        return ['id' => (string) Str::uuid(), 'filename' => $upload->getClientOriginalName(), 'path' => $path, 'batch' => $order->version, 'mime_type' => $upload->getMimeType(), 'uploaded_at' => now()->toIso8601String(), 'uploaded_by' => $request->user()->name];
    }

    public function options(): JsonResponse
    {
        return response()->json(['kinds' => Orders::KINDS, 'first_matrix_cents' => (int) config('payment_orders.first_matrix_cents'), 'additional_matrix_cents' => (int) config('payment_orders.additional_matrix_cents'), 'franchise_verification_cents' => (int) config('payment_orders.franchise_verification_cents'), 'verification_per_unit' => (bool) config('payment_orders.verification_per_unit')]);
    }

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'search' => ['nullable', 'string', 'max:120']]);
        $orders = PaymentOrder::query()->when(! Orders::staff($request->user()), fn ($query) => $query->where('user_id', $request->user()->id))
            ->when($data['search'] ?? null, fn ($query, string $search) => $query->where(fn ($query) => $query->where('reference', 'like', '%'.$search.'%')->orWhere('application_reference', 'like', '%'.$search.'%')->orWhere('cooperative_name', 'like', '%'.$search.'%')->orWhere('order_number', 'like', '%'.$search.'%')))
            ->latest('id')->paginate(20);

        return response()->json(['orders' => PaymentOrderResource::collection($orders->items())->resolve($request), 'pagination' => ['page' => $orders->currentPage(), 'last_page' => $orders->lastPage(), 'total' => $orders->total()]]);
    }

    public function show(Request $request, PaymentOrder $order): JsonResponse
    {
        $this->authorizeOrder($request, $order);

        return response()->json(['order' => (new PaymentOrderResource($order))->resolve($request)]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->hasAccessRole('client'), 403);
        $data = $request->validate([
            'submission_key' => ['required', 'uuid'], 'kind' => ['required', Rule::in(array_keys(Orders::KINDS))],
            'application_id' => ['nullable', 'integer'], 'application_reference' => ['required_without:application_id', 'nullable', 'string', 'max:120'],
            'matrix_quantity' => ['required', 'integer', 'min:1', 'max:'.(Orders::allowsBulkMatrices((string) $request->input('kind')) ? 10000 : 1)], 'verification_quantity' => ['nullable', 'integer', 'in:1'],
            'notes' => ['nullable', 'string', 'max:2000'], 'documents' => ['required', 'array', 'min:1', 'max:3'],
            'documents.*' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120'],
        ]);
        $paths = [];
        try {
            $order = DB::transaction(function () use ($request, $data, &$paths): PaymentOrder {
                $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
                abort_unless($user->status === 'approved' && $user->hasAccessRole('client'), 403);
                $existing = PaymentOrder::where('user_id', $user->id)->where('submission_key', $data['submission_key'])->first();
                if ($existing) {
                    return $existing;
                }
                $application = isset($data['application_id']) ? FranchiseApplication::whereKey($data['application_id'])->firstOrFail() : FranchiseApplication::where('reference', trim($data['application_reference']))->first();
                if ($application) {
                    abort_unless($application->user_id === $user->id, 403, 'Select an application owned by your cooperative.');
                    $allowed = match ($data['kind']) {
                        'special_permit' => ['special_permit'], 'provisional_authority', 'mtop_registration' => ['new'], default => ['renewal']
                    };
                    abort_unless(in_array($application->application_type, $allowed, true), 422, 'The payment purpose does not match the selected application.');
                }
                $reference = $application?->reference ?? trim($data['application_reference']);
                abort_if($reference === '', 422, 'Enter an application reference.');
                $duplicates = PaymentOrder::where('user_id', $user->id)->where('application_reference', $reference);
                if (Orders::allowsBulkMatrices($data['kind'])) {
                    $duplicates->where('kind', $data['kind'])->where('receipt_status', '!=', 'verified');
                } else {
                    $duplicates->whereIn('kind', ['mtop_registration', 'mtop_renewal']);
                }
                abort_if($duplicates->exists(), 409, 'A payment order request already exists for this application. Open the existing request to view its status or submit corrections.');
                $order = new PaymentOrder;
                $order->submission_key = $data['submission_key'];
                $order->user_id = $user->id;
                $order->franchise_application_id = $application?->id;
                $order->application_reference = $reference;
                $order->kind = $data['kind'];
                $order->matrix_quantity = (int) $data['matrix_quantity'];
                $order->verification_quantity = 1;
                $order->cooperative_name = $user->cooperative_name ?: $user->name;
                $order->representative_name = $user->name;
                $order->official_email = $user->email;
                $order->issuance_status = 'requested';
                $order->receipt_status = 'none';
                $order->version = 0;
                $order->supporting_documents = [];
                $order->history = [];
                $order->request_notes = $data['notes'] ?? null;
                $order->save();
                $order->reference = 'OPR-'.now('Asia/Manila')->format('Y').'-'.str_pad((string) $order->id, 6, '0', STR_PAD_LEFT);
                $files = [];
                foreach ($request->file('documents') as $index => $upload) {
                    $file = $this->file($request, 'documents.'.$index, $order);
                    $paths[] = $file['path'];
                    $files[] = $file;
                }
                $order->supporting_documents = $files;
                Orders::event($order, $user, 'requested', $data['notes'] ?? 'Documents submitted for issuance of an Order of Payment.', ['matrix_quantity' => $order->matrix_quantity, 'verification_quantity' => $order->verification_quantity]);
                $order->save();

                return $order;
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        return response()->json(['order' => (new PaymentOrderResource($order))->resolve($request), 'message' => 'Your request was submitted. Check this panel for issuance updates.'], 201);
    }

    public function update(Request $request, PaymentOrder $order): JsonResponse
    {
        abort_unless(Orders::staff($request->user()), 403);
        $data = $request->validate([
            'action' => ['required', Rule::in(['approve_and_issue', 'request_correction', 'verify_payment', 'reject_receipt'])],
            'version' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'max:2000'],
            'fee_basis' => ['nullable', 'string', 'max:1000'],
            'approved_document_ids' => ['required_if:action,approve_and_issue', 'array'], 'approved_document_ids.*' => ['uuid', 'distinct'],
            'fee_lines' => ['prohibited'], 'total_cents' => ['prohibited'],

        ]);
        DB::transaction(function () use ($request, $order, $data): void {
            $actor = $request->user()->fresh();
            abort_unless(Orders::staff($actor), 403);
            $record = PaymentOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
            Orders::checkVersion($record, (int) $data['version']);
            $reason = trim($data['reason']);
            abort_if($reason === '', 422, 'Enter the reason for this action.');
            if ($data['action'] === 'approve_and_issue') {
                abort_unless($record->issuance_status === 'requested', 422, 'Only a submitted request can be issued. Issued orders cannot be changed.');
                abort_if(empty($record->supporting_documents), 422, 'Supporting documents are required.');
                $activeBatch = max(array_column($record->supporting_documents, 'batch'));
                foreach ($record->supporting_documents as $file) {
                    if ($file['batch'] === $activeBatch) {
                        abort_unless(Storage::disk('local')->exists($file['path']), 422, 'A supporting document is missing. Request a replacement.');
                    }
                }
                $required = array_column(array_values(array_filter($record->supporting_documents, fn (array $file): bool => $file['batch'] === $activeBatch)), 'id');
                $approved = $data['approved_document_ids'];
                sort($required);
                sort($approved);
                abort_unless($required === $approved, 422, 'Approve every current supporting document before generating the order.');
                if (! Orders::allowsBulkMatrices($record->kind)) {
                    $record->matrix_quantity = 1;
                    $record->verification_quantity = 1;
                }
                $lines = Orders::feeLines($record->kind, $record->matrix_quantity, $record->verification_quantity);
                $total = array_sum(array_column($lines, 'amount_cents'));
                $record->documents_approved_at = now();
                $record->documents_approved_by = $actor->name;
                Orders::event($record, $actor, 'documents_approved', $reason, ['document_ids' => $required]);
                $record->order_number = 'OP-'.now('Asia/Manila')->format('Y').'-'.str_pad((string) $record->id, 6, '0', STR_PAD_LEFT);
                $record->fee_lines = $lines;
                $record->total_cents = $total;
                $record->fee_basis = trim($data['fee_basis'] ?? '') ?: (Orders::allowsBulkMatrices($record->kind) ? 'Fare Matrix: PHP 100 for the first copy and PHP 50 for each additional copy. No Franchise Verification Fee applies to this payment purpose.' : 'One Fare Matrix: PHP 100. Franchise Verification Fee: PHP 50. One payment order per application.');
                $record->payment_instructions = 'Pay at the City Treasury Department. Present this Order of Payment and keep the official receipt. Upload the receipt in TRACES for payment verification.';
                $record->issued_by = $actor->id;
                $record->issuer_name = $actor->name;
                $record->issued_at = now();
                $record->issuance_status = 'issued';
                $record->correction_notes = null;
            } elseif ($data['action'] === 'request_correction') {
                abort_unless($record->issuance_status === 'requested', 422, 'Corrections can be requested before issuance only.');
                $record->issuance_status = 'needs_correction';
                $record->correction_notes = $reason;
            } else {
                abort_unless($record->issuance_status === 'issued' && $record->receipt_status === 'submitted', 422, 'A submitted receipt is required before payment verification.');
                $receipts = $record->receipt_versions;
                $latest = count($receipts) - 1;
                if ($data['action'] === 'verify_payment') {
                    abort_unless(Storage::disk('local')->exists($receipts[$latest]['path']), 422, 'The receipt file is missing. Request a replacement.');
                    abort_unless($receipts[$latest]['amount_cents'] === $record->total_cents, 422, 'The receipt amount does not match this order.');
                    $record->receipt_status = 'verified';
                    $record->verified_by = $actor->id;
                    $record->verifier_name = $actor->name;
                    $record->verified_at = now();
                    $receipts[$latest]['status'] = 'verified';
                } else {
                    $record->receipt_status = 'needs_correction';
                    $record->correction_notes = $reason;
                    $receipts[$latest]['status'] = 'needs_correction';
                }
                $record->receipt_versions = $receipts;
            }
            Orders::event($record, $actor, $data['action'] === 'approve_and_issue' ? 'issued' : $data['action'], $reason, ['matrix_quantity' => $record->matrix_quantity, 'verification_quantity' => $record->verification_quantity, 'order_number' => $record->order_number, 'issuance_status' => $record->issuance_status, 'receipt_status' => $record->receipt_status, 'receipt_id' => collect($record->receipt_versions ?? [])->last()['id'] ?? null]);
            $record->save();
        });

        return response()->json(['order' => (new PaymentOrderResource($order->fresh()))->resolve($request), 'message' => 'Payment order updated.']);
    }

    public function documents(Request $request, PaymentOrder $order): JsonResponse
    {
        $this->authorizeOrder($request, $order, true);
        $data = $request->validate(['version' => ['required', 'integer'], 'reason' => ['required', 'string', 'max:2000'], 'matrix_quantity' => ['sometimes', 'integer', 'min:1', 'max:'.(Orders::allowsBulkMatrices($order->kind) ? 10000 : 1)], 'verification_quantity' => ['sometimes', 'integer', 'in:1'], 'documents' => ['required', 'array', 'min:1', 'max:3'], 'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png', 'max:5120']]);
        $paths = [];
        try {
            DB::transaction(function () use ($request, $order, $data, &$paths): void {
                $record = PaymentOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                Orders::checkVersion($record, (int) $data['version']);
                abort_unless($record->issuance_status === 'needs_correction', 422, 'Replacement documents can be submitted when corrections are requested.');
                $record->matrix_quantity = Orders::allowsBulkMatrices($record->kind) ? (int) ($data['matrix_quantity'] ?? $record->matrix_quantity) : 1;
                $record->verification_quantity = 1;
                $files = $record->supporting_documents;
                foreach ($request->file('documents') as $index => $upload) {
                    $file = $this->file($request, 'documents.'.$index, $record);
                    $paths[] = $file['path'];
                    $files[] = $file;
                }
                $record->supporting_documents = $files;
                $record->issuance_status = 'requested';
                $record->correction_notes = null;
                Orders::event($record, $request->user(), 'documents_resubmitted', trim($data['reason']), ['matrix_quantity' => $record->matrix_quantity, 'verification_quantity' => $record->verification_quantity]);
                $record->save();
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($paths);
            throw $exception;
        }

        return response()->json(['order' => (new PaymentOrderResource($order->fresh()))->resolve($request), 'message' => 'Updated documents submitted for issuance.']);
    }

    public function receipt(Request $request, PaymentOrder $order): JsonResponse
    {
        $this->authorizeOrder($request, $order, true);
        $data = $request->validate(['version' => ['required', 'integer'], 'receipt_number' => ['required', 'string', 'max:100'], 'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now('Asia/Manila')->toDateString()], 'amount' => ['required', 'string'], 'receipt' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:5120']]);
        $path = null;
        try {
            DB::transaction(function () use ($request, $order, $data, &$path): void {
                $record = PaymentOrder::whereKey($order->id)->lockForUpdate()->firstOrFail();
                Orders::checkVersion($record, (int) $data['version']);
                abort_unless($record->issuance_status === 'issued' && in_array($record->receipt_status, ['none', 'needs_correction'], true), 422, 'An issued order awaiting a receipt is required.');
                $amount = Orders::cents($data['amount']);
                abort_unless($amount === $record->total_cents, 422, 'The receipt amount must match the total on this order.');
                abort_if(trim($data['receipt_number']) === '', 422, 'Enter the official receipt number.');
                $file = $this->file($request, 'receipt', $record);
                $path = $file['path'];
                $record->receipt_versions = [...($record->receipt_versions ?? []), [...$file, 'receipt_number' => trim($data['receipt_number']), 'paid_on' => $data['paid_on'], 'amount_cents' => $amount, 'status' => 'submitted']];
                $record->receipt_status = 'submitted';
                $record->receipt_submitted_at = now();
                $record->correction_notes = null;
                Orders::event($record, $request->user(), 'receipt_submitted', 'Official receipt '.trim($data['receipt_number']).' submitted for verification.', ['receipt_id' => $file['id']]);
                $record->save();
            });
        } catch (Throwable $exception) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $exception;
        }

        return response()->json(['order' => (new PaymentOrderResource($order->fresh()))->resolve($request), 'message' => 'Receipt submitted. Payment is awaiting staff verification.']);
    }

    public function document(Request $request, PaymentOrder $order, string $file): StreamedResponse
    {
        $this->authorizeOrder($request, $order);
        $entry = collect([...($order->supporting_documents ?? []), ...($order->receipt_versions ?? [])])->firstWhere('id', $file);
        abort_unless($entry && Storage::disk('local')->exists($entry['path']), 404);
        $mime = Storage::disk('local')->mimeType($entry['path']);
        abort_unless(in_array($mime, ['application/pdf', 'image/jpeg', 'image/png'], true), 415);

        return Storage::disk('local')->response($entry['path'], basename($entry['filename']), ['Content-Type' => $mime, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'], 'inline');
    }

    public function print(Request $request, PaymentOrder $order): Response
    {
        $this->authorizeOrder($request, $order);
        abort_unless($order->issuance_status === 'issued' && $order->documents_approved_at, 422, 'This Order of Payment has not been issued yet.');
        $response = response()->view('payment-order', ['order' => $order, 'kindLabel' => Orders::KINDS[$order->kind]])->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
        if ($request->boolean('download')) {
            $response->header('Content-Disposition', 'attachment; filename="'.$order->order_number.'.html"');
        }

        return $response;
    }
}
