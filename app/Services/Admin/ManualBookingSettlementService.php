<?php

namespace App\Services\Admin;

use App\Enums\BookingStatus;
use App\Enums\PaymentStatus;
use App\Jobs\NotifyCustomerOfPaidBooking;
use App\Jobs\NotifyMuthowifOfPaidBooking;
use App\Models\BookingPayment;
use App\Models\MuthowifBooking;
use App\Models\User;
use App\Services\AffiliateCommissionService;
use App\Support\CustomerBookingBroadcast;
use App\Support\PaymentFlowLog;
use Illuminate\Support\Facades\DB;

/**
 * Settlement manual oleh admin untuk pembayaran (mis. Moota) yang webhook-nya tidak masuk.
 * Meniru hasil akhir ProcessMootaWebhookForBookingPayments: booking paid + baris pembayaran settlement.
 */
final class ManualBookingSettlementService
{
    public function __construct(
        private readonly AffiliateCommissionService $affiliateCommissions,
    ) {}

    /**
     * Booking yang boleh di-settle manual: confirmed (muthowif sudah menerima) dan belum dibayar.
     */
    public function canSettle(MuthowifBooking $booking): bool
    {
        return $booking->status === BookingStatus::Confirmed
            && $booking->payment_status === PaymentStatus::Pending;
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function settle(MuthowifBooking $booking, User $admin): array
    {
        $bookingId = (string) $booking->getKey();

        try {
            $result = DB::transaction(function () use ($bookingId, $admin): array {
                /** @var MuthowifBooking $locked */
                $locked = MuthowifBooking::query()->whereKey($bookingId)->lockForUpdate()->firstOrFail();

                if ($locked->payment_status === PaymentStatus::Paid) {
                    return ['ok' => false, 'message' => __('admin.service_monitor.settle_already_paid')];
                }

                if (! $this->canSettle($locked)) {
                    return ['ok' => false, 'message' => __('admin.service_monitor.settle_not_allowed')];
                }

                /** @var BookingPayment|null $payment */
                $payment = BookingPayment::query()
                    ->where('muthowif_booking_id', $locked->getKey())
                    ->whereNotIn('status', ['settlement', 'capture'])
                    ->orderByDesc('created_at')
                    ->lockForUpdate()
                    ->first();

                if ($payment === null) {
                    return ['ok' => false, 'message' => __('admin.service_monitor.settle_no_payment')];
                }

                $now = now();

                $meta = is_array($payment->gateway_notification_payload) ? $payment->gateway_notification_payload : [];
                $meta['manual_settlement'] = [
                    'by_user_id' => (string) $admin->getKey(),
                    'by_name' => $admin->name,
                    'at' => $now->toIso8601String(),
                    'previous_status' => $payment->status,
                ];

                $previous = (string) $payment->status;
                $payment->status = 'settlement';
                $payment->settled_at = $now;
                $payment->gateway_notification_payload = $meta;
                $payment->save();

                $locked->payment_status = PaymentStatus::Paid;
                $locked->paid_at = $now;
                $locked->save();

                $this->affiliateCommissions->createPendingFromSettledPayment($payment);

                PaymentFlowLog::info('admin.manual_settlement', [
                    'booking_id' => $locked->getKey(),
                    'booking_code' => $locked->booking_code,
                    'payment_id' => $payment->getKey(),
                    'from_payment_status' => $previous,
                    'admin_id' => $admin->getKey(),
                ]);

                return ['ok' => true, 'message' => __('admin.service_monitor.settle_ok', ['code' => $locked->booking_code])];
            });
        } catch (\Throwable $e) {
            report($e);

            return ['ok' => false, 'message' => __('admin.service_monitor.settle_failed', ['error' => $e->getMessage()])];
        }

        if ($result['ok']) {
            NotifyMuthowifOfPaidBooking::dispatchAfterResponse($bookingId);
            NotifyCustomerOfPaidBooking::dispatchAfterResponse($bookingId);
            CustomerBookingBroadcast::afterResponse($bookingId);
        }

        return $result;
    }
}
