<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\WhatsAppIntentDetector;
use App\Services\WhatsAppProductPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class WhatsAppBotCatalogController extends Controller
{
    private const RESTRICTED_SUBCATEGORY_REGEX = '/\b(controlad[oa]s?|psicotropic[oa]s?|estupefacientes?|antibioticos?|receta|dispositivos? medicos?|reactivos? de diagnostico)\b/';
    private const ACTIVE_VALUES = ['ACTIVO', '1', 1, 'TRUE', 'true', 'ON', 'YES'];

    public function overview(Request $request, WhatsAppIntentDetector $language): JsonResponse
    {
        $this->allowAdmin($request);

        $hasProdCat = Schema::hasColumn('products', 'category_id');
        $hasProdSub = Schema::hasColumn('products', 'subcategory_id');
        $hasSubCat = Schema::hasTable('subcategories') && Schema::hasColumn('subcategories', 'category_id');

        $rawTotals = DB::table('products')
            ->whereIn('activo', self::ACTIVE_VALUES)
            ->selectRaw('whatsapp_classification, COUNT(*) as total')
            ->groupBy('whatsapp_classification')
            ->pluck('total', 'whatsapp_classification')
            ->all();

        $totals = $this->normalizeCounts($rawTotals);

        $categories = Schema::hasTable('categories')
            ? DB::table('categories')->orderBy('name')->get(['id', 'name'])
            : collect();
        $subcategories = Schema::hasTable('subcategories')
            ? DB::table('subcategories')->orderBy('name')->get($hasSubCat ? ['id', 'name', 'category_id'] : ['id', 'name'])
            : collect();

        $catCounts = [];
        if ($hasProdCat) {
            $catRows = DB::table('products')
                ->whereIn('activo', self::ACTIVE_VALUES)
                ->selectRaw('COALESCE(category_id, 0) as cid, whatsapp_classification, COUNT(*) as total')
                ->groupBy('cid', 'whatsapp_classification')
                ->get();
            foreach ($catRows as $r) {
                $catCounts[(int) $r->cid][$r->whatsapp_classification] = (int) $r->total;
            }
        }

        $subCounts = [];
        if ($hasProdSub) {
            $subRows = DB::table('products')
                ->whereIn('activo', self::ACTIVE_VALUES)
                ->selectRaw('COALESCE(subcategory_id, 0) as sid, whatsapp_classification, COUNT(*) as total')
                ->groupBy('sid', 'whatsapp_classification')
                ->get();
            foreach ($subRows as $r) {
                $subCounts[(int) $r->sid][$r->whatsapp_classification] = (int) $r->total;
            }
        }

        $subsByCat = $subcategories->groupBy(fn ($s) => $hasSubCat ? (int) ($s->category_id ?? 0) : 0);

        $categoryList = $categories->map(function ($cat) use ($catCounts, $subsByCat, $subCounts, $language, $hasSubCat) {
            $cid = (int) $cat->id;
            $counts = $this->normalizeCounts($catCounts[$cid] ?? []);
            $subs = ($subsByCat->get($cid) ?? collect())->map(function ($sub) use ($subCounts, $language, $hasSubCat, $cid) {
                $sid = (int) $sub->id;
                $sCounts = $this->normalizeCounts($subCounts[$sid] ?? []);
                $restricted = (bool) preg_match(self::RESTRICTED_SUBCATEGORY_REGEX, $language->normalize((string) $sub->name));

                return [
                    'id' => $sid,
                    'category_id' => $hasSubCat ? (int) ($sub->category_id ?? $cid) : $cid,
                    'name' => $sub->name,
                    'restricted_by_policy' => $restricted,
                    'counts' => $sCounts,
                ];
            })->values()->all();

            return [
                'id' => $cid,
                'name' => $cat->name,
                'counts' => $counts,
                'subcategories' => $subs,
            ];
        })->values()->all();

        if (!empty($catCounts[0])) {
            $orphanSubs = !$hasSubCat ? ($subsByCat->get(0) ?? collect())->map(function ($sub) use ($subCounts, $language) {
                $sid = (int) $sub->id;
                return [
                    'id' => $sid,
                    'category_id' => 0,
                    'name' => $sub->name,
                    'restricted_by_policy' => (bool) preg_match(self::RESTRICTED_SUBCATEGORY_REGEX, $language->normalize((string) $sub->name)),
                    'counts' => $this->normalizeCounts($subCounts[$sid] ?? []),
                ];
            })->values()->all() : [];

            $categoryList[] = [
                'id' => 0,
                'name' => 'Sin categoría asignada',
                'counts' => $this->normalizeCounts($catCounts[0]),
                'subcategories' => $orphanSubs,
            ];
        }

        return response()->json([
            'totals' => $totals,
            'categories' => $categoryList,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function products(Request $request, WhatsAppProductPolicy $policy): JsonResponse
    {
        $this->allowAdmin($request);

        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:160'],
            'category_id' => ['nullable', 'integer', 'min:0'],
            'subcategory_id' => ['nullable', 'integer', 'min:0'],
            'classification' => ['nullable', Rule::in(['all', ...WhatsAppProductPolicy::CLASSIFICATIONS])],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'between:10,60'],
        ]);

        $catNames = Schema::hasTable('categories') ? DB::table('categories')->pluck('name', 'id')->all() : [];
        $subNames = Schema::hasTable('subcategories') ? DB::table('subcategories')->pluck('name', 'id')->all() : [];

        $query = $this->buildFilteredQuery([
            'search' => $data['search'] ?? null,
            'category_id' => $data['category_id'] ?? null,
            'subcategory_id' => $data['subcategory_id'] ?? null,
            'current_classification' => ($data['classification'] ?? 'all') === 'all' ? null : $data['classification'],
        ]);

        $selectCols = array_values(array_filter([
            'id', 'nombre', 'marca', 'nombreComun', 'precio', 'whatsapp_classification',
            Schema::hasColumn('products', 'barra') ? 'barra' : null,
            Schema::hasColumn('products', 'registroSanitario') ? 'registroSanitario' : null,
            Schema::hasColumn('products', 'category_id') ? 'category_id' : null,
            Schema::hasColumn('products', 'subcategory_id') ? 'subcategory_id' : null,
        ]));

        $perPage = (int) ($data['per_page'] ?? 25);
        $paginator = $query->orderBy('nombre')->orderBy('id')->paginate($perPage, $selectCols);

        $items = collect($paginator->items())->map(function (Product $product) use ($policy, $catNames, $subNames) {
            return [
                'id' => (int) $product->id,
                'nombre' => $product->nombre,
                'marca' => $product->marca,
                'nombreComun' => $product->nombreComun,
                'barra' => $product->barra ?? null,
                'registroSanitario' => $product->registroSanitario ?? null,
                'precio' => $product->precio !== null ? number_format((float) $product->precio, 2, ',', '.') : null,
                'category_id' => $product->category_id !== null ? (int) $product->category_id : null,
                'category_name' => $product->category_id ? ($catNames[$product->category_id] ?? null) : null,
                'subcategory_id' => $product->subcategory_id !== null ? (int) $product->subcategory_id : null,
                'subcategory_name' => $product->subcategory_id ? ($subNames[$product->subcategory_id] ?? null) : null,
                'whatsapp_classification' => $product->whatsapp_classification ?: 'pending',
                'can_be_otc' => !$policy->isRestricted($product, true),
                'can_be_non_regulated' => !$policy->isRestricted($product, false),
            ];
        })->all();

        return response()->json([
            'data' => $items,
            'total' => $paginator->total(),
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function updateProduct(Request $request, int $id, WhatsAppProductPolicy $policy): JsonResponse
    {
        $this->allowAdmin($request);

        $data = $request->validate([
            'classification' => ['required', Rule::in(WhatsAppProductPolicy::CLASSIFICATIONS)],
        ]);
        $classification = $data['classification'];
        $product = Product::findOrFail($id);

        if ($classification === 'otc' && $policy->isRestricted($product, true)) {
            return response()->json([
                'message' => 'Este producto pertenece a una subcategoría o registro sanitario restringido (antibióticos, controlados, receta o dispositivos) y no puede habilitarse como OTC.',
            ], 422);
        }
        if ($classification === 'non_regulated' && $policy->isRestricted($product, false)) {
            return response()->json([
                'message' => 'Este producto tiene registro sanitario o término clínico; si es de venta libre usa la opción OTC (solo precio y disponibilidad).',
            ], 422);
        }

        $payload = ['whatsapp_classification' => $classification];
        if (Schema::hasColumn('products', 'updated_at')) {
            $payload['updated_at'] = now();
        }
        DB::table('products')->where('id', $product->id)->update($payload);

        return response()->json([
            'id' => (int) $product->id,
            'whatsapp_classification' => $classification,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function bulkUpdate(Request $request, WhatsAppProductPolicy $policy): JsonResponse
    {
        $this->allowAdmin($request);

        $data = $request->validate([
            'classification' => ['required', Rule::in(WhatsAppProductPolicy::CLASSIFICATIONS)],
            'scope' => ['required', Rule::in(['category', 'subcategory', 'ids', 'filtered'])],
            'category_id' => ['nullable', 'integer', 'min:0'],
            'subcategory_id' => ['nullable', 'integer', 'min:0'],
            'product_ids' => ['nullable', 'array', 'max:500'],
            'product_ids.*' => ['integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:160'],
            'current_classification' => ['nullable', Rule::in(['all', ...WhatsAppProductPolicy::CLASSIFICATIONS])],
        ]);

        $classification = $data['classification'];
        $scope = $data['scope'];

        if ($scope === 'category' && ($data['category_id'] ?? null) === null) {
            abort(422, 'Debes indicar la categoría.');
        }
        if ($scope === 'subcategory' && empty($data['subcategory_id'])) {
            abort(422, 'Debes indicar la subcategoría.');
        }
        if ($scope === 'ids' && empty($data['product_ids'])) {
            abort(422, 'Debes seleccionar al menos un producto.');
        }

        $query = match ($scope) {
            'category' => Product::query()->whereIn('activo', self::ACTIVE_VALUES)->where(
                (int) $data['category_id'] === 0
                    ? fn ($q) => $q->whereNull('category_id')->orWhere('category_id', 0)
                    : fn ($q) => $q->where('category_id', (int) $data['category_id'])
            ),
            'subcategory' => Product::query()->whereIn('activo', self::ACTIVE_VALUES)->where('subcategory_id', (int) $data['subcategory_id']),
            'ids' => Product::query()->whereIn('activo', self::ACTIVE_VALUES)->whereIn('id', array_map('intval', $data['product_ids'])),
            'filtered' => $this->buildFilteredQuery([
                'search' => $data['search'] ?? null,
                'category_id' => $data['category_id'] ?? null,
                'subcategory_id' => $data['subcategory_id'] ?? null,
                'current_classification' => ($data['current_classification'] ?? 'all') === 'all' ? null : $data['current_classification'],
            ]),
        };

        $updatePayload = ['whatsapp_classification' => $classification];
        if (Schema::hasColumn('products', 'updated_at')) {
            $updatePayload['updated_at'] = now();
        }

        if (!in_array($classification, ['otc', 'non_regulated'], true)) {
            $updated = (clone $query)->update($updatePayload);

            return response()->json([
                'updated' => $updated,
                'skipped_restricted' => 0,
                'classification' => $classification,
            ])->header('Cache-Control', 'private, no-store');
        }

        $allowOtc = $classification === 'otc';
        $updated = 0;
        $skipped = 0;
        $chunkCols = array_values(array_filter([
            'id', 'nombre',
            Schema::hasColumn('products', 'subcategory_id') ? 'subcategory_id' : null,
            Schema::hasColumn('products', 'registroSanitario') ? 'registroSanitario' : null,
        ]));

        $query->select($chunkCols)
            ->orderBy('id')
            ->chunkById(500, function ($chunk) use ($policy, $allowOtc, $updatePayload, &$updated, &$skipped) {
                $allowedIds = [];
                foreach ($chunk as $product) {
                    if ($policy->isRestricted($product, $allowOtc)) {
                        $skipped++;
                    } else {
                        $allowedIds[] = (int) $product->id;
                    }
                }
                if ($allowedIds) {
                    $updated += DB::table('products')->whereIn('id', $allowedIds)->update($updatePayload);
                }
            });

        return response()->json([
            'updated' => $updated,
            'skipped_restricted' => $skipped,
            'classification' => $classification,
        ])->header('Cache-Control', 'private, no-store');
    }

    private function buildFilteredQuery(array $filters): Builder
    {
        $query = Product::query()->whereIn('activo', self::ACTIVE_VALUES);

        if (($filters['category_id'] ?? null) !== null && $filters['category_id'] !== '' && Schema::hasColumn('products', 'category_id')) {
            $cid = (int) $filters['category_id'];
            if ($cid === 0) {
                $query->where(fn ($q) => $q->whereNull('category_id')->orWhere('category_id', 0));
            } else {
                $query->where('category_id', $cid);
            }
        }
        if (!empty($filters['subcategory_id']) && Schema::hasColumn('products', 'subcategory_id')) {
            $query->where('subcategory_id', (int) $filters['subcategory_id']);
        }
        if (!empty($filters['current_classification'])) {
            $query->where('whatsapp_classification', (string) $filters['current_classification']);
        }
        $search = trim((string) ($filters['search'] ?? ''));
        if ($search !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
            $hasBarra = Schema::hasColumn('products', 'barra');
            $hasReg = Schema::hasColumn('products', 'registroSanitario');
            $query->where(function ($q) use ($like, $hasBarra, $hasReg) {
                $q->where('nombre', 'like', $like)
                    ->orWhere('marca', 'like', $like)
                    ->orWhere('nombreComun', 'like', $like);
                if ($hasBarra) {
                    $q->orWhere('barra', 'like', $like);
                }
                if ($hasReg) {
                    $q->orWhere('registroSanitario', 'like', $like);
                }
            });
        }

        return $query;
    }

    private function normalizeCounts(array $raw): array
    {
        $out = [
            'otc' => (int) ($raw['otc'] ?? 0),
            'non_regulated' => (int) ($raw['non_regulated'] ?? 0),
            'prescription' => (int) ($raw['prescription'] ?? 0),
            'controlled' => (int) ($raw['controlled'] ?? 0),
            'pending' => (int) ($raw['pending'] ?? 0),
        ];
        $out['total'] = array_sum($out);

        return $out;
    }

    private function allowAdmin(Request $request): void
    {
        abort_unless((int) $request->user()?->id === 1, 403);
    }
}
