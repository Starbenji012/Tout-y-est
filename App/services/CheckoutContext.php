<?php
declare(strict_types=1);
namespace App\Services;

use App\Core\Session;
use DomainException;

/** Parcours indépendants, jamais un panier de remplacement. Aucun prix client. */
final class CheckoutContext
{
    private const TTL = 7200;
    private const LIMIT = 20;

    public static function create(int $userId, ?array $selection = null, ?array $resumeSummary = null): string
    {
        $contexts = self::all();
        // Ne pas évincer silencieusement un autre onglet encore actif.
        $openCount = count(array_filter($contexts, static fn (array $context): bool => empty($context['completed'])));
        if ($openCount >= self::LIMIT) throw new DomainException('Trop de parcours ouverts. Réessayez après leur expiration.');
        $id = bin2hex(random_bytes(24));
        $contexts[$id] = ['userId' => $userId, 'expires' => time() + self::TTL,
            'origin' => $selection === null ? 'cart' : 'buy_now', 'selection' => $selection,
            'resumeSummary' => self::normalizeResumeSummary($resumeSummary, $selection),
            'key' => bin2hex(random_bytes(32)), 'draft' => null, 'quotes' => [], 'completed' => false];
        Session::set('_checkout_contexts', $contexts);
        return $id;
    }

    public static function get(string $id, int $userId, bool $claim = false): array
    {
        $contexts = self::all();
        $context = $contexts[$id] ?? null;
        if (!preg_match('/^[a-f0-9]{48}$/D', $id) || !is_array($context)
            || ($context['userId'] !== 0 && $context['userId'] !== $userId)) {
            throw new DomainException('Ce parcours est expiré, invalide ou appartient à un autre compte. Recommencez depuis le produit ou le panier.');
        }
        if ($claim && $userId > 0 && $context['userId'] === 0) {
            $context['userId'] = $userId;
            $contexts[$id] = $context;
            Session::set('_checkout_contexts', $contexts);
        }
        return $context;
    }

    public static function quote(string $id, int $userId, string $fingerprint): string
    {
        $context = self::get($id, $userId);
        $token = bin2hex(random_bytes(16));
        $context['quotes'][$token] = $fingerprint;
        $context['quotes'] = array_slice($context['quotes'], -10, null, true);
        self::save($id, $context);
        return $token;
    }

    public static function delivery(string $id, int $userId, array $draft): void
    {
        $context = self::get($id, $userId);
        $context['draft'] = $draft;
        self::save($id, $context);
    }

    /** Masque un parcours après création de commande, sans supprimer sa clé idempotente. */
    public static function complete(string $id, int $userId): void
    {
        $context = self::get($id, $userId);
        if ($userId < 1 || $context['userId'] !== $userId) {
            throw new DomainException('Ce parcours n’appartient pas à ce compte.');
        }
        $context['completed'] = true;
        self::save($id, $context);
    }

    public static function returnPath(string $path, int $userId): ?string
    {
        if (!preg_match('~^/checkout\?context=([a-f0-9]{48})$~D', $path, $matches)) return null;
        try { self::get($matches[1], $userId); return $path; } catch (DomainException) { return null; }
    }

    public static function resumable(int $userId): array
    {
        return array_filter(self::all(), static fn (mixed $context, mixed $id): bool =>
            $userId > 0
            && is_string($id)
            && preg_match('/^[a-f0-9]{48}$/D', $id) === 1
            && is_array($context)
            && ($context['userId'] ?? null) === $userId
            && empty($context['completed'])
            && self::isValidResumeContext($context), ARRAY_FILTER_USE_BOTH);
    }

    private static function isValidResumeContext(array $context): bool
    {
        if (!is_int($context['expires'] ?? null) || $context['expires'] <= time()
            || !in_array($context['origin'] ?? null, ['cart', 'buy_now'], true)
            || !is_string($context['key'] ?? null)
            || !preg_match('/^[a-f0-9]{64}$/D', $context['key'])
            || !is_array($context['quotes'] ?? null)
            || !array_key_exists('draft', $context)
            || ($context['draft'] !== null && !is_array($context['draft']))) {
            return false;
        }

        if ($context['origin'] === 'cart') return ($context['selection'] ?? null) === null
            && ($context['resumeSummary'] ?? null) === null;

        $selection = $context['selection'] ?? null;
        $summary = $context['resumeSummary'] ?? null;
        $summaryValid = $summary === null || (is_array($summary) && self::isValidResumeSummary($summary));
        return $summaryValid && is_array($selection)
            && is_int($selection['productId'] ?? null) && $selection['productId'] > 0
            && is_int($selection['variantId'] ?? null) && $selection['variantId'] > 0
            && is_int($selection['quantity'] ?? null) && $selection['quantity'] > 0 && $selection['quantity'] <= 99;
    }

    private static function isValidResumeSummary(array $summary): bool
    {
        if (!is_string($summary['productName'] ?? null) || $summary['productName'] === ''
            || !is_array($summary['options'] ?? null)
            || !is_int($summary['quantity'] ?? null) || $summary['quantity'] < 1 || $summary['quantity'] > 99) {
            return false;
        }
        foreach ($summary['options'] as $option) {
            if (!is_array($option) || !is_string($option['name'] ?? null) || !is_string($option['value'] ?? null)) return false;
        }
        return true;
    }

    private static function normalizeResumeSummary(?array $summary, ?array $selection): ?array
    {
        if ($selection === null || $summary === null) return null;
        $name = is_string($summary['productName'] ?? null) ? trim($summary['productName']) : '';
        if ($name === '') return null;
        $cut = static fn (string $value, int $length): string => function_exists('mb_substr')
            ? mb_substr($value, 0, $length)
            : substr($value, 0, $length);
        $options = [];
        foreach (is_array($summary['options'] ?? null) ? $summary['options'] : [] as $option) {
            if (!is_array($option)) continue;
            $optionName = is_string($option['name'] ?? null) ? trim($option['name']) : '';
            $value = is_string($option['value'] ?? null) ? trim($option['value']) : '';
            if ($optionName !== '' && $value !== '') $options[] = ['name' => $cut($optionName, 80), 'value' => $cut($value, 120)];
        }
        return ['productName' => $cut($name, 160), 'options' => array_slice($options, 0, 3),
            'quantity' => min(99, max(1, (int) ($selection['quantity'] ?? 1)))];
    }

    private static function all(): array
    {
        $contexts = Session::get('_checkout_contexts', []);
        return array_filter(is_array($contexts) ? $contexts : [], static fn ($c): bool => is_array($c) && ($c['expires'] ?? 0) > time());
    }

    private static function save(string $id, array $context): void
    {
        $contexts = self::all();
        $contexts[$id] = $context;
        Session::set('_checkout_contexts', $contexts);
    }
}
