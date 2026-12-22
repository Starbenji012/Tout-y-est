<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\AdminCategory;
use DomainException;
use PDOException;

require_once __DIR__ . '/ProductFormValidationException.php';

/** Règles métier V1 des catégories administrables. */
final class AdminCategoryService
{
    public function __construct(private readonly AdminAccessService $access, private readonly AdminCategory $categories) {}

    public function authorize(): void { $this->access->requireCurrentAdmin(); }

    public function listing(mixed $query = ''): array
    {
        $this->authorize();
        if (!is_string($query) || !mb_check_encoding($query,'UTF-8')) throw new DomainException('Recherche invalide.',422);
        $query = trim($query);
        if (self::length($query) > 100 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/',$query)) throw new DomainException('Recherche invalide.',422);
        return ['categories'=>$this->categories->listing($query),'query'=>$query];
    }

    public function form(?int $id = null): array
    {
        $this->authorize();
        if ($id === null) return ['category'=>null];
        $category = $this->categories->find($id);
        if ($category === null) throw new DomainException('Catégorie introuvable.',404);
        $counts = $this->categories->productCounts($id);
        return ['category'=>$category,'productCount'=>$counts['associated'],'visibleProductCount'=>$counts['visible']];
    }

    public function save(array $input): array
    {
        $this->authorize();
        $allowed = ['_token','id_categorie','nom','description'];
        if (array_diff(array_keys($input),$allowed)) throw new DomainException('Paramètres non autorisés.',422);
        $id = filter_var($input['id_categorie'] ?? '0',FILTER_VALIDATE_INT);
        if ($id === false || $id < 0) throw new DomainException('Catégorie invalide.',422);
        $name = is_string($input['nom'] ?? null) ? trim($input['nom']) : '';
        $description = is_string($input['description'] ?? null) ? trim($input['description']) : '';
        $errors = [];
        if (!mb_check_encoding($name,'UTF-8') || $name === '' || self::length($name) > 100 || preg_match('/[\x00-\x1F\x7F]/u',$name)) $errors['nom'] = 'Indiquez un nom de 1 à 100 caractères.';
        if (!mb_check_encoding($description,'UTF-8') || self::length($description) > 5000 || str_contains($description,"\0")) $errors['description'] = 'La description ne peut pas dépasser 5 000 caractères.';
        if ($errors !== []) throw new ProductFormValidationException($errors);

        if ($id > 0) {
            if ($this->categories->find($id) === null) throw new DomainException('Cette catégorie n’existe plus.',404);
            $this->categories->update($id,$name,$description);
            return ['id'=>$id,'message'=>'Catégorie modifiée.'];
        }

        $base = self::slug($name);
        for ($attempt=0; $attempt<5; $attempt++) {
            $slug = $attempt === 0 ? $base : substr($base,0,105).'-'.bin2hex(random_bytes(6));
            if ($this->categories->slugExists($slug)) continue;
            try {
                return ['id'=>$this->categories->create($name,$slug,$description),'message'=>'Catégorie créée.'];
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? 0) !== 1062) throw $error;
            }
        }
        throw new DomainException('Impossible de créer un lien unique pour cette catégorie. Réessayez.',409);
    }

    public function status(int $id, mixed $status): array
    {
        $this->authorize();
        if ($id < 1 || !in_array($status,['actif','inactif'],true)) throw new DomainException('Action de catégorie invalide.',422);
        $category = $this->categories->find($id);
        if ($category === null) throw new DomainException('Catégorie introuvable.',404);
        if ($category['statut'] === $status) return ['message'=>$status==='actif'?'Cette catégorie est déjà active.':'Cette catégorie est déjà inactive.'];
        $this->categories->setStatus($id,$status);
        return ['message'=>$status==='actif'?'Catégorie réactivée.':'Catégorie désactivée.'];
    }

    private static function length(string $value): int { return function_exists('mb_strlen') ? mb_strlen($value,'UTF-8') : strlen($value); }

    private static function slug(string $name): string
    {
        $ascii = iconv('UTF-8','ASCII//TRANSLIT//IGNORE',$name);
        $slug = trim((string)preg_replace('/[^a-z0-9]+/','-',strtolower($ascii === false ? '' : $ascii)),'-');
        return substr($slug === '' ? 'categorie' : $slug,0,120);
    }
}
