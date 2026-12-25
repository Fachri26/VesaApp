<?php

namespace App\Http\Controllers\Web;

use App\Exceptions\Documents\DocumentLockedException;
use App\Exceptions\Documents\InvalidTransitionException;
use App\Exceptions\Documents\PaymentRejectedException;
use App\Exceptions\Payments\OverpaymentException;
use App\Exceptions\Payments\SimilarPaymentException;
use App\Http\Controllers\Controller;
use App\Http\Requests\ReversePaymentRequest;
use App\Http\Requests\StorePaymentRequest;
use App\Models\Document;
use App\Models\Payment;
use App\Services\Payments\PaymentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use InvalidArgumentException;

class PaymentController extends Controller
{
    public function __construct(
        private readonly PaymentService $payments,
    ) {}

    public function store(StorePaymentRequest $request, Document $document): RedirectResponse
    {
        Gate::authorize('create', Payment::class);

        $data = $request->validated();

        try {
            $payment = $this->payments->record(
                (int) $document->id,
                (string) $data['paid_on'],
                (int) $data['amount'],
                (string) $data['method'],
                isset($data['notes']) ? (string) $data['notes'] : null,
                $request->user(),
                (bool) ($data['as_overpayment'] ?? false),
                (bool) ($data['confirm_similar'] ?? false),
            );
        } catch (OverpaymentException $exception) {
            return back()
                ->withErrors(['overpayment' => $exception->getMessage()])
                ->withInput();
        } catch (SimilarPaymentException $exception) {
            return back()
                ->withErrors(['similar' => $exception->getMessage()])
                ->withInput();
        } catch (PaymentRejectedException|DocumentLockedException|InvalidTransitionException|InvalidArgumentException $exception) {
            return back()
                ->withErrors(['payment' => $exception->getMessage()])
                ->withInput();
        }

        $message = $payment === null
            ? 'Pembayaran melebihi sisa tagihan disimpan untuk ditinjau.'
            : 'Pembayaran berhasil dicatat.';

        Inertia::flash('status', $message);

        return redirect()
            ->route('documents.show', $document)
            ->with('status', $message);
    }

    public function reverse(ReversePaymentRequest $request, Payment $payment): RedirectResponse
    {
        Gate::authorize('reverse', $payment);

        try {
            $this->payments->reverse(
                (int) $payment->id,
                (string) $request->validated('reason'),
                $request->user(),
            );
        } catch (PaymentRejectedException|DocumentLockedException|InvalidTransitionException|InvalidArgumentException $exception) {
            return back()
                ->withErrors(['payment' => $exception->getMessage()])
                ->withInput();
        }

        $warning = $this->payments->receiptWarning($payment);
        $message = 'Pembayaran berhasil dibalik.';

        Inertia::flash('status', $message);

        if ($warning !== null) {
            Inertia::flash('warning', $warning);
        }

        $invoiceId = $payment->invoice_id;

        if ($invoiceId !== null) {
            $redirect = redirect()
                ->route('documents.show', (int) $invoiceId)
                ->with('status', $message);
        } else {
            $redirect = redirect()
                ->back()
                ->with('status', $message);
        }

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }
}
