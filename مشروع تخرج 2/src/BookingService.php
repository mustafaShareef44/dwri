<?php
declare(strict_types=1);

namespace Dawri;

use PDO;
use PDOException;
use Throwable;

final class BookingService
{
    private const ACTIVE = "'booked','arrived','called','in_service'";

    public static function create(PDO $db, int $userId, int $slotId, string $requestKey): array
    {
        $existing = self::byRequest($db, $userId, $requestKey);
        if ($existing) {
            return $existing;
        }

        $db->beginTransaction();
        try {
            $slotQuery = $db->prepare(
                'SELECT sl.id, sl.capacity, sl.is_open, sl.starts_at_utc, sl.ends_at_utc,
                        s.name AS service_name, s.is_active
                 FROM service_slots sl
                 JOIN services s ON s.id = sl.service_id
                 WHERE sl.id = :id
                 FOR UPDATE'
            );
            $slotQuery->execute(['id' => $slotId]);
            $slot = $slotQuery->fetch();
            if (!$slot || !(int)$slot['is_open'] || !(int)$slot['is_active']) {
                throw new HttpException(409, 'الفترة غير متاحة.');
            }
            if (strtotime($slot['starts_at_utc'] . ' UTC') <= time()) {
                throw new HttpException(409, 'لا يمكن الحجز في فترة بدأت أو انتهت.');
            }

            $count = $db->prepare(
                'SELECT COUNT(*) FROM bookings
                 WHERE service_slot_id = :slot AND status IN (' . self::ACTIVE . ')'
            );
            $count->execute(['slot' => $slotId]);
            if ((int)$count->fetchColumn() >= (int)$slot['capacity']) {
                throw new HttpException(409, 'اكتملت سعة الفترة.');
            }

            $publicCode = self::publicCode();
            $insert = $db->prepare(
                "INSERT INTO bookings (user_id, service_slot_id, public_code, request_key, status)
                 VALUES (:user_id, :slot_id, :public_code, :request_key, 'booked')"
            );
            $insert->execute([
                'user_id' => $userId,
                'slot_id' => $slotId,
                'public_code' => $publicCode,
                'request_key' => $requestKey,
            ]);
            $bookingId = (int)$db->lastInsertId();
            self::event($db, $bookingId, $userId, null, 'booked', 'booking_created');
            self::audit($db, $userId, 'booking.created', 'booking', $bookingId);
            $db->commit();

            return [
                'id' => $bookingId,
                'public_code' => $publicCode,
                'status' => 'booked',
                'service_name' => $slot['service_name'],
                'starts_at_utc' => $slot['starts_at_utc'],
                'ends_at_utc' => $slot['ends_at_utc'],
            ];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            if ($exception instanceof HttpException) {
                throw $exception;
            }
            if ($exception instanceof PDOException && $exception->getCode() === '23000') {
                $existing = self::byRequest($db, $userId, $requestKey);
                if ($existing) {
                    return $existing;
                }
                throw new HttpException(409, 'لديك حجز نشط لهذه الفترة بالفعل.');
            }
            throw $exception;
        }
    }

    public static function cancel(PDO $db, int $userId, int $bookingId): array
    {
        $db->beginTransaction();
        try {
            $query = $db->prepare('SELECT id, status FROM bookings WHERE id = :id AND user_id = :user FOR UPDATE');
            $query->execute(['id' => $bookingId, 'user' => $userId]);
            $booking = $query->fetch();
            if (!$booking) {
                throw new HttpException(404, 'الحجز غير موجود.');
            }
            if ($booking['status'] !== 'booked') {
                throw new HttpException(409, 'لا يمكن إلغاء الحجز بعد تأكيد الحضور.');
            }
            $update = $db->prepare("UPDATE bookings SET status = 'cancelled' WHERE id = :id");
            $update->execute(['id' => $bookingId]);
            self::event($db, $bookingId, $userId, 'booked', 'cancelled', 'reviewer_cancelled');
            self::audit($db, $userId, 'booking.cancelled', 'booking', $bookingId);
            $db->commit();
            return ['id' => $bookingId, 'status' => 'cancelled'];
        } catch (Throwable $exception) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    public static function event(PDO $db, int $bookingId, ?int $actorId, ?string $from, string $to, ?string $note): void
    {
        $query = $db->prepare(
            'INSERT INTO booking_events (booking_id, actor_user_id, from_status, to_status, note_code)
             VALUES (:booking, :actor, :from_status, :to_status, :note)'
        );
        $query->execute([
            'booking' => $bookingId,
            'actor' => $actorId,
            'from_status' => $from,
            'to_status' => $to,
            'note' => $note,
        ]);
    }

    public static function audit(PDO $db, ?int $actorId, string $action, string $entity, ?int $entityId): void
    {
        $query = $db->prepare(
            'INSERT INTO audit_logs (actor_user_id, action_code, entity_type, entity_id)
             VALUES (:actor, :action, :entity, :entity_id)'
        );
        $query->execute([
            'actor' => $actorId,
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
        ]);
    }

    public static function byRequest(PDO $db, int $userId, string $requestKey): ?array
    {
        $query = $db->prepare(
            'SELECT b.id, b.public_code, b.status, s.name AS service_name,
                    sl.starts_at_utc, sl.ends_at_utc
             FROM bookings b
             JOIN service_slots sl ON sl.id = b.service_slot_id
             JOIN services s ON s.id = sl.service_id
             WHERE b.user_id = :user AND b.request_key = :request_key'
        );
        $query->execute(['user' => $userId, 'request_key' => $requestKey]);
        $row = $query->fetch();
        return $row ?: null;
    }

    private static function publicCode(): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $bytes = random_bytes(10);
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= $alphabet[ord($bytes[$i]) % strlen($alphabet)];
        }
        return $code;
    }
}
