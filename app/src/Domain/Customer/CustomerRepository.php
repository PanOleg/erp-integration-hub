<?php

declare(strict_types=1);

namespace App\Domain\Customer;

use App\Core\Database;

/**
 * Клієнти. Ключ дедуплікації — нормалізований телефон, запасний — email.
 * Це прибирає типову проблему «один клієнт — п'ять карток» при імпорті з кількох магазинів.
 */
final class CustomerRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Нормалізація українських номерів до формату 380XXXXXXXXX.
     * «(067) 123-45-67», «+38 067 1234567», «0671234567» → «380671234567».
     */
    public static function normalizePhone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '') {
            return null;
        }
        if (strlen($digits) === 10 && $digits[0] === '0') {
            $digits = '38' . $digits;
        }

        return $digits;
    }

    /** Знаходить клієнта за телефоном/email або створює нового. Повертає id. */
    public function upsert(array $data): int
    {
        $phone = self::normalizePhone($data['phone'] ?? null);
        $email = isset($data['email']) && $data['email'] !== '' ? mb_strtolower(trim((string) $data['email'])) : null;

        $existing = null;
        if ($phone !== null) {
            $existing = $this->db->fetchOne('SELECT * FROM customers WHERE phone = ?', [$phone]);
        }
        if ($existing === null && $email !== null) {
            $existing = $this->db->fetchOne('SELECT * FROM customers WHERE email = ? ORDER BY id LIMIT 1', [$email]);
        }

        $fields = array_filter([
            'name' => trim((string) ($data['name'] ?? '')),
            'phone' => $phone,
            'email' => $email,
            'city' => $data['city'] ?? null,
            'country' => isset($data['country']) ? strtoupper((string) $data['country']) : null,
            'type' => $data['type'] ?? null,
            'company' => $data['company'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        if ($existing !== null) {
            // Не перетираємо телефон, якщо клієнта знайшли за email (телефон може бути зайнятий).
            unset($fields['phone']);
            if ($fields !== []) {
                $this->db->update('customers', $fields, ['id' => $existing['id']]);
            }

            return (int) $existing['id'];
        }

        return $this->db->insert('customers', $fields);
    }
}
