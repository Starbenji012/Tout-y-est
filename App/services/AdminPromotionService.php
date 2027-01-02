<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\Promotion;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use PDO;
use Throwable;

/** Parcours Admin des promotions ; le service public reste la source du calcul. */
final class AdminPromotionService
{
    public function __construct(private readonly PDO $database, private readonly AdminAccessService $access, private readonly Promotion $promotions, private readonly ?AdminActivityLogger $activity = null) {}

    public function authorize(): int { return $this->access->requireCurrentAdmin(); }

    public function listing(array $input = []): array
    {
        $this->authorize();
        foreach (['q','statut','page'] as $key) if (isset($input[$key]) && !is_string($input[$key])) throw new DomainException('Filtre de promotions invalide.', 422);
        $query = trim($input['q'] ?? '');
        if (preg_match('//u', $query) !== 1 || self::length($query) > 100 || preg_match('/[\x00-\x1f\x7f]/', $query)) throw new DomainException('Recherche invalide.', 422);
        $status = $input['statut'] ?? '';
        if (!in_array($status, ['', 'programmee', 'en_cours', 'terminee', 'desactivee', 'dates_a_confirmer'], true)) throw new DomainException('Statut de promotion invalide.', 422);
        $pageValue = $input['page'] ?? '1';
        if (!ctype_digit($pageValue) || (int)$pageValue < 1 || filter_var($pageValue, FILTER_VALIDATE_INT) === false) throw new DomainException('Page invalide.', 422);
        $now = $this->promotions->utcNow();
        $data = $this->promotions->page($query, $status, (int)$pageValue, 20, $now);
        foreach ($data['rows'] as &$row) {
            $row['status_label'] = self::statusLabel((string)$row['calculated_status']);
            $row['start_label'] = self::localDate((string)$row['date_debut'], (bool)$row['dates_utc_confirmees']);
            $row['end_label'] = self::localDate((string)$row['date_fin'], (bool)$row['dates_utc_confirmees']);
            $row['can_edit'] = (bool)$row['dates_utc_confirmees'] && $row['date_fin'] > $now;
            $row['can_reactivate'] = (string)$row['calculated_status'] === 'desactivee' && (bool)$row['dates_utc_confirmees'] && $row['date_fin'] > $now;
            $row['can_deactivate'] = (string)$row['calculated_status'] !== 'desactivee' && (string)$row['calculated_status'] !== 'terminee' && (bool)$row['dates_utc_confirmees'];
        }
        unset($row);
        return $data + ['query' => $query, 'status' => $status, 'paginationUrl' => '/admin/promotions?' . http_build_query(['q' => $query, 'statut' => $status])];
    }

    public function form(?int $id = null, array $old = [], string $productQuery = ''): array
    {
        $this->authorize();
        $campaign = $id === null ? null : $this->promotions->find($id);
        if ($id !== null && $campaign === null) throw new DomainException('Promotion introuvable.', 404);
        $now = $this->promotions->utcNow();
        $productIds = [];
        $categoryId = null;
        $targetType = 'products';
        if ($old !== []) {
            $productIds = self::sanitizeIds($old['id_produits'] ?? []);
            $targetType = ($old['type_cible'] ?? '') === 'category' ? 'category' : 'products';
            $candidate = filter_var($old['id_categorie'] ?? null, FILTER_VALIDATE_INT);
            $categoryId = $candidate === false || $candidate < 1 ? null : (int)$candidate;
        } elseif ($campaign !== null) {
            $productIds = $this->promotions->productTargets($id);
            $categories = $this->promotions->categoryTargets($id);
            if ($categories !== [] && $productIds === []) { $targetType = 'category'; $categoryId = $categories[0]; }
        }
        $query = trim($productQuery);
        $productOptions = $this->promotions->products($query, 30);
        $selectedOptions = $this->promotions->productsByIds($productIds);
        $seen = array_fill_keys(array_map(static fn(array $row): int => (int)$row['id_produit'], $productOptions), true);
        foreach ($selectedOptions as $product) if (!isset($seen[(int)$product['id_produit']])) $productOptions[] = $product;
        $editable = $campaign === null || ((bool)$campaign['dates_utc_confirmees'] && $campaign['date_fin'] > $now);
        $values = [
            'nom' => (string)($campaign['nom'] ?? ''),
            'pourcentage' => (string)($campaign['pourcentage'] ?? ''),
            'date_debut' => $campaign !== null && (bool)$campaign['dates_utc_confirmees'] ? self::utcDateToLocal((string)$campaign['date_debut']) : '',
            'date_fin' => $campaign !== null && (bool)$campaign['dates_utc_confirmees'] ? self::utcDateToLocal((string)$campaign['date_fin']) : '',
        ];
        if ($old !== []) foreach (['nom','pourcentage','date_debut','date_fin'] as $key) if (is_string($old[$key] ?? null)) $values[$key] = $old[$key];
        return [
            'campaign' => $campaign,
            'editable' => $editable,
            'historicalDatesUnconfirmed' => $campaign !== null && !(bool)$campaign['dates_utc_confirmees'],
            'formValues' => $values,
            'productOptions' => $productOptions,
            'productQuery' => $query,
            'selectedProductIds' => $productIds,
            'targetType' => $targetType,
            'categoryId' => $categoryId,
            'categories' => $this->promotions->categories(),
        ];
    }

    public function searchProducts(mixed $query): array
    {
        $this->authorize();
        if (!is_string($query) || preg_match('//u', $query) !== 1 || self::length($query) > 100 || preg_match('/[\x00-\x1f\x7f]/', $query)) throw new DomainException('Recherche de produit invalide.', 422);
        return $this->promotions->products(trim($query), 30);
    }

    public function save(array $input): array
    {
        $this->authorize();
        $idValue = filter_var($input['id_promotion'] ?? '0', FILTER_VALIDATE_INT);
        if ($idValue === false || $idValue < 0) throw new DomainException('Promotion invalide.', 422);
        $id = (int)$idValue;
        $name = is_string($input['nom'] ?? null) ? trim($input['nom']) : '';
        $percentageRaw = is_string($input['pourcentage'] ?? null) ? $input['pourcentage'] : '';
        $type = is_string($input['type_cible'] ?? null) ? $input['type_cible'] : '';
        $productsRaw = $input['id_produits'] ?? [];
        $categoryRaw = $input['id_categorie'] ?? '';
        $startRaw = is_string($input['date_debut'] ?? null) ? $input['date_debut'] : '';
        $endRaw = is_string($input['date_fin'] ?? null) ? $input['date_fin'] : '';
        $errors = [];
        if (preg_match('//u', $name) !== 1 || $name === '' || self::length($name) > 150 || preg_match('/[\x00-\x1f\x7f]/', $name)) $errors['nom'] = 'Indiquez un nom de 1 à 150 caractères.';
        try { $percentage = PromotionService::normalizePercentage($percentageRaw); } catch (\InvalidArgumentException $error) { $errors['pourcentage'] = $error->getMessage(); $percentage = ''; }
        try { $start = PromotionService::adminDateToUtc($startRaw); } catch (\InvalidArgumentException $error) { $errors['date_debut'] = 'Indiquez une date de début valide, en heure de Kinshasa.'; $start = ''; }
        try { $end = PromotionService::adminDateToUtc($endRaw); } catch (\InvalidArgumentException $error) { $errors['date_fin'] = 'Indiquez une date de fin valide, en heure de Kinshasa.'; $end = ''; }
        if ($start !== '' && $end !== '' && $end <= $start) $errors['date_fin'] = 'La fin doit être postérieure au début.';
        if (!in_array($type, ['products','category'], true)) $errors['type_cible'] = 'Choisissez des produits ou une catégorie.';
        $productIds = $type === 'products' ? self::normalizeProductIds($productsRaw, $errors) : [];
        $categoryId = filter_var($categoryRaw === '' ? null : $categoryRaw, FILTER_VALIDATE_INT);
        if ($type === 'products' && $productIds === []) $errors['id_produits'] = 'Sélectionnez au moins un produit.';
        if ($type === 'category' && ($categoryId === false || $categoryId === null || $categoryId < 1)) $errors['id_categorie'] = 'Sélectionnez une catégorie.';
        if ($errors !== []) throw new PromotionFormValidationException($errors);
        $categoryId = $type === 'category' ? (int)$categoryId : null;
        $isUpdate = $id > 0;

        $this->database->beginTransaction();
        try {
            $actor=$this->access->requireCurrentAdmin(true);$actorRole=$this->access->currentAdminIdentity(true)['role'];
            $now = $this->promotions->utcNow();
            if ($end <= $now) throw new DomainException('La date de fin doit être dans le futur.', 422);
            $campaign = $id > 0 ? $this->promotions->find($id, true) : null;
            if ($id > 0 && $campaign === null) throw new DomainException('Promotion introuvable.', 404);
            if ($campaign !== null && (!(bool)$campaign['dates_utc_confirmees'] || $campaign['date_fin'] <= $now)) throw new DomainException('Cette campagne ne peut plus être modifiée. Actualisez la liste.', 409);
            if (!$this->promotions->targetExists($type, $productIds, $categoryId)) throw new DomainException('Un produit ou une catégorie sélectionné n’existe plus. Actualisez la page.', 409);
            $overlaps = $this->promotions->overlaps($type, $productIds, $categoryId, $start, $end, $id > 0 ? $id : null);
            if ($id > 0) $this->promotions->update($id, $name, $percentage, $start, $end, $now);
            else $id = $this->promotions->create($name, $percentage, $start, $end, $now);
            $this->promotions->replaceTargets($id, $type, $productIds, $categoryId);
            $this->activity?->record($actor,$actorRole,$isUpdate?'promotion_updated':'promotion_created','promotion',$id,$isUpdate?'Campagne promotionnelle modifiée.':'Campagne promotionnelle créée.');
            $this->database->commit();
            return ['id' => $id, 'overlaps' => $overlaps, 'message' => $overlaps === [] ? 'Promotion enregistrée.' : self::overlapMessage($overlaps)];
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    public function deactivate(int $id): string
    {
        return $this->changeStatus($id, 'inactif');
    }

    public function reactivate(int $id): string
    {
        return $this->changeStatus($id, 'actif');
    }

    public function deactivationForm(int $id): array
    {
        $this->authorize();
        $campaign = $id > 0 ? $this->promotions->find($id) : null;
        if ($campaign === null) throw new DomainException('Promotion introuvable.', 404);
        $now = $this->promotions->utcNow();
        if (!(bool)$campaign['dates_utc_confirmees'] || $campaign['date_fin'] <= $now || $campaign['statut'] !== 'actif') throw new DomainException('Cette campagne ne peut plus être désactivée.', 409);
        return ['campaign' => $campaign];
    }

    private function changeStatus(int $id, string $status): string
    {
        $this->authorize();
        if ($id < 1) throw new DomainException('Promotion invalide.', 422);
        $this->database->beginTransaction();
        try {
            $actor=$this->access->requireCurrentAdmin(true);$actorRole=$this->access->currentAdminIdentity(true)['role'];
            $campaign = $this->promotions->find($id, true);
            if ($campaign === null) throw new DomainException('Promotion introuvable.', 404);
            $now = $this->promotions->utcNow();
            if (!(bool)$campaign['dates_utc_confirmees']) throw new DomainException('Les dates historiques de cette campagne ne sont pas confirmées. Elle ne peut pas être activée.', 409);
            if ($campaign['date_fin'] <= $now) throw new DomainException('La date de fin est dépassée. Cette campagne est en consultation seule.', 409);
            if ($status === 'inactif' && $campaign['statut'] !== 'actif') throw new DomainException('Cette campagne est déjà désactivée.', 409);
            if ($status === 'actif' && $campaign['statut'] === 'actif') throw new DomainException('Cette campagne est déjà active.', 409);
            $this->promotions->setStatus($id, $status);
            $this->activity?->record($actor,$actorRole,$status==='actif'?'promotion_reactivated':'promotion_deactivated','promotion',$id,$status==='actif'?'Campagne réactivée.':'Campagne désactivée.');
            $this->database->commit();
            return $status === 'actif' ? 'Promotion réactivée.' : 'Promotion désactivée.';
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) $this->database->rollBack();
            throw $error;
        }
    }

    private static function normalizeProductIds(mixed $input, array &$errors): array
    {
        if (!is_array($input)) { $errors['id_produits'] = 'La sélection des produits est invalide.'; return []; }
        if (count($input) > 100) { $errors['id_produits'] = 'Sélectionnez au maximum 100 produits à la fois.'; return []; }
        $ids = [];
        foreach ($input as $value) {
            $id = filter_var($value, FILTER_VALIDATE_INT);
            if ($id === false || $id < 1) { $errors['id_produits'] = 'La sélection contient un produit invalide.'; return []; }
            $ids[] = (int)$id;
        }
        return array_values(array_unique($ids));
    }

    private static function sanitizeIds(mixed $input): array
    {
        if (!is_array($input)) return [];
        $ids = [];
        foreach ($input as $value) { $id = filter_var($value, FILTER_VALIDATE_INT); if ($id !== false && $id > 0) $ids[] = (int)$id; }
        return array_values(array_unique($ids));
    }

    private static function length(string $value): int { return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value); }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'programmee' => 'Programmée', 'en_cours' => 'En cours', 'terminee' => 'Terminée', 'desactivee' => 'Désactivée', default => 'Dates à confirmer',
        };
    }

    private static function localDate(string $utc, bool $confirmed): string
    {
        if (!$confirmed) return 'À confirmer';
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Kinshasa'))->format('d/m/Y à H:i');
    }

    private static function utcDateToLocal(string $utc): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Africa/Kinshasa'))->format('Y-m-d\TH:i');
    }

    private static function overlapMessage(array $overlaps): string
    {
        $names = array_map(static fn(array $row): string => (string)$row['nom'], $overlaps);
        return 'Promotion enregistrée. Attention : chevauchement avec ' . implode(', ', $names) . '. Une seule réduction, la plus avantageuse, sera appliquée.';
    }
}
