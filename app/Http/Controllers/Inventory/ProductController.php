<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Concerns\AuthorizesBranchAccess;
use App\Http\Controllers\Controller;
use App\Models\Barcode;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductImage;
use App\Services\InventoryBackgroundContext;
use App\Services\InventoryOutbox;
use App\Support\SystemPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class ProductController extends Controller
{
    use AuthorizesBranchAccess;

    private const PRODUCT_IMAGE_PRIVATE_DISK = 'local';

    private const PRODUCT_IMAGE_LEGACY_DISK = 'public';

    private function calculateMarginPercentage($cost, $salePrice): ?float
    {
        $cost = (float) $cost;
        $salePrice = (float) $salePrice;

        if ($cost <= 0) {
            return null;
        }

        return round((($salePrice - $cost) / $cost) * 100, 2);
    }

    private function canManagePricing(Request $request): bool
    {
        return $request->user()?->hasPermission('inventory.products.manage-pricing') ?? false;
    }

    /**
     * Los datos del catálogo se pueden consultar sin exponer existencias, lotes
     * ni caducidades. Esta misma lista se usa en Inventario-Producto para no
     * dejar una ruta antigua con una regla de acceso distinta.
     */
    private function canUseInventoryData(Request $request): bool
    {
        return $request->user()?->all_permissions
            ->pluck('name')
            ->intersect(BranchInventoryController::INVENTORY_PERMISSIONS)
            ->isNotEmpty() ?? false;
    }

    private function resolvePresentationPricing(array &$data, bool $canManagePricing, ?Product $currentProduct = null): void
    {
        $hasBoxPresentation = (bool) ($data['has_box_presentation'] ?? false);
        $hasPackagePresentation = (bool) ($data['has_package_presentation'] ?? false);
        $costPerPiece = (float) $data['cost_per_piece'];
        $costPerBox = $hasBoxPresentation ? (float) $data['cost_per_box'] : null;

        foreach (['piece', 'box'] as $presentation) {
            $modeKey = "{$presentation}_pricing_mode";
            $marginKey = "{$presentation}_margin_percentage";
            $priceKey = "sale_price_per_{$presentation}";
            $cost = (float) ($data["cost_per_{$presentation}"] ?? 0);

            if ($presentation === 'box' && ! $hasBoxPresentation) {
                $data[$modeKey] = 'manual';
                $data[$marginKey] = null;

                continue;
            }

            if (! $canManagePricing) {
                $data[$modeKey] = $currentProduct?->$modeKey ?? 'percentage';
                $data[$marginKey] = $currentProduct ? $currentProduct->$marginKey : 10;
                $data[$priceKey] = $currentProduct
                    ? ($currentProduct->$priceKey ?? ($presentation === 'piece' ? $currentProduct->sale_price : 0))
                    : round($cost * 1.10, 2);
                if ($data[$modeKey] === 'percentage' && $data[$marginKey] !== null && $cost > 0) {
                    $data[$priceKey] = round($cost * (1 + ((float) $data[$marginKey] / 100)), 2);
                } elseif ($cost <= 0) {
                    $data[$modeKey] = 'manual';
                    $data[$marginKey] = null;
                }

                continue;
            }

            $data[$modeKey] = $data[$modeKey] ?? 'manual';
            if ($data[$modeKey] === 'percentage') {
                if ($cost <= 0 || ! isset($data[$marginKey])) {
                    throw ValidationException::withMessages([
                        $marginKey => 'Para calcular por porcentaje, captura un costo mayor a cero y un porcentaje. Con costo cero, usa precio manual.',
                    ]);
                }
                $data[$priceKey] = round($cost * (1 + ((float) $data[$marginKey] / 100)), 2);
            } else {
                $data[$marginKey] = null;
            }
        }

        if ($hasPackagePresentation && ! $canManagePricing) {
            $data['sale_price_per_package'] = $currentProduct
                ? (float) ($currentProduct->sale_price_per_package ?? 0)
                : round(((float) $data['cost_per_package']) * 1.10, 2);
        }

        $pieceMargin = $this->calculateMarginPercentage($costPerPiece, $data['sale_price_per_piece']);
        $boxMargin = $hasBoxPresentation
            ? $this->calculateMarginPercentage($costPerBox, $data['sale_price_per_box'])
            : null;
        $packageMargin = $hasPackagePresentation
            ? $this->calculateMarginPercentage((float) $data['cost_per_package'], $data['sale_price_per_package'])
            : null;

        $margins = array_filter([$pieceMargin, $packageMargin, $boxMargin], fn ($margin) => $margin !== null);

        if ($margins !== [] && min($margins) < 10 && ! ($canManagePricing && ($data['allow_low_margin'] ?? false))) {
            throw ValidationException::withMessages([
                ($pieceMargin !== null && $pieceMargin < 10 ? 'sale_price_per_piece' : ($packageMargin !== null && $packageMargin < 10 ? 'sale_price_per_package' : 'sale_price_per_box')) => 'El porcentaje de ganancia no puede ser menor al 10%. Un administrador debe autorizar esta excepción.',
            ]);
        }

        // Existing modules keep using the base-unit fields until their own migration.
        $data['cost'] = $costPerPiece;
        $data['sale_price'] = $data['sale_price_per_piece'];
        $data['margin_percentage'] = $pieceMargin;
    }

    /**
     * El precio de venta y su margen son datos administrados. Inventario puede
     * registrar el producto, pero el sistema calcula un margen inicial del 10%.
     */
    private function resolvePricing(array &$data, bool $canManagePricing, ?Product $currentProduct = null): void
    {
        if (! $canManagePricing) {
            $data['sale_price'] = $currentProduct
                ? (float) $currentProduct->sale_price
                : round(((float) $data['cost']) * 1.10, 2);
        }

        $margin = $this->calculateMarginPercentage($data['cost'], $data['sale_price']);
        $pricingChanged = ! $currentProduct
            || (float) $currentProduct->cost !== (float) $data['cost']
            || (float) $currentProduct->sale_price !== (float) $data['sale_price'];

        if ($pricingChanged && $margin !== null && $margin < 10 && ! ($canManagePricing && ($data['allow_low_margin'] ?? false))) {
            throw ValidationException::withMessages([
                'sale_price' => 'El porcentaje de ganancia no puede ser menor al 10%. Un administrador debe autorizar esta excepción.',
            ]);
        }

        $data['margin_percentage'] = $margin;
    }

    public function snapshot(Request $request, Branch $branch, int $productId): JsonResponse
    {
        $this->abortIfUserCannotAccessBranch($request, $branch);
        $canUseInventoryData = $this->canUseInventoryData($request);

        $branchProduct = BranchProduct::query()
            ->with([
                'branch:id,name,slug',
                'product:id,name,search_aliases,image,description,category_id,cost,sale_price,margin_percentage,piece_pricing_mode,box_pricing_mode,piece_margin_percentage,box_margin_percentage,unit,inventory_unit,pieces_per_box,pieces_per_package,packages_per_box,has_box_presentation,has_package_presentation,inventory_quantity_mode,cost_per_piece,sale_price_per_piece,cost_per_box,sale_price_per_box,cost_per_package,sale_price_per_package,active,created_at,updated_at,catalog_version',
                'product.category:id,product_department_id,name',
                'product.category.productDepartment:id,name',
                'product.barcodes:id,product_id,code',
                'product.images:id,product_id,path,position',
            ])
            ->when($canUseInventoryData, fn ($query) => $query
                ->withCount(['activeBatches as active_batches_count']))
            ->where('branch_id', $branch->id)
            ->where('product_id', $productId)
            ->where('status', BranchProduct::STATUS_ACTIVE)
            ->first();

        if (! $branchProduct) {
            return response()->json([
                'product' => null,
            ]);
        }

        $branchIds = BranchProduct::query()
            ->where('product_id', $productId)
            ->where('status', BranchProduct::STATUS_ACTIVE)
            ->whereIn('branch_id', $request->user()->accessibleBranchIds())
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        return response()->json([
            'product' => $this->serializeProductRow($branchProduct, $branchIds, $canUseInventoryData),
        ]);
    }

    public function image(Product $product)
    {
        if (! $product->image) {
            abort(404);
        }

        $disk = $this->resolveImageDisk($product->image);

        if (! $disk) {
            abort(404);
        }

        return Storage::disk($disk)->response($product->image);
    }

    public function galleryImage(Product $product, ProductImage $productImage)
    {
        abort_unless($productImage->product_id === $product->id, 404);

        $disk = $this->resolveImageDisk($productImage->path);

        if (! $disk) {
            abort(404);
        }

        return Storage::disk($disk)->response($productImage->path);
    }

    public function store(Request $request, Branch $branch)
    {
        $this->abortIfUserCannotAccessBranch($request, $branch);
        $canManagePricing = $this->canManagePricing($request);
        $this->normalizeProductPayload($request);

        $data = $request->validate([
            'barcodes' => ['nullable', 'array'],
            'barcodes.*' => ['nullable', 'string', 'max:100', 'distinct'],
            'inventory_unit' => ['required', Rule::in(['pza', 'kg'])],
            'has_box_presentation' => ['nullable', 'boolean'],
            'has_package_presentation' => ['nullable', 'boolean'],
            'pieces_per_box' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_box_presentation') && ! (bool) $request->boolean('has_package_presentation')), 'nullable', 'integer', 'min:2', 'max:999'],
            'pieces_per_package' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_package_presentation')), 'nullable', 'integer', 'min:2', 'max:999'],
            'packages_per_box' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_box_presentation') && (bool) $request->boolean('has_package_presentation')), 'nullable', 'integer', 'min:2', 'max:999'],
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\p{C}]+$/u'],
            'search_aliases' => ['nullable', 'array', 'max:30'],
            'search_aliases.*' => ['nullable', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u', 'distinct:ignore_case'],
            'image' => ['nullable', 'image', 'max:2048'],
            'images' => ['nullable', 'array', 'max:8'],
            'images.*' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'image_order' => ['nullable', 'array', 'max:8'],
            'image_order.*' => ['string', 'max:100', 'distinct'],
            'has_gallery_images' => ['nullable', 'boolean'],

            'min_stock' => $this->minimumStockRules((string) $request->input('inventory_unit')),
            'product_department_id' => ['nullable', 'required_with:category_name', 'exists:product_departments,id'],
            'category_id' => ['nullable', 'required_without:category_name', 'exists:categories,id'],
            'category_name' => ['nullable', 'required_without:category_id', 'string', 'max:255'],
            'cost_per_piece' => ['required', 'numeric', 'min:0'],
            'sale_price_per_piece' => $canManagePricing
                ? ['required', 'numeric', 'min:0']
                : ['nullable', 'numeric', 'min:0'],
            'cost_per_box' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_box_presentation')), 'nullable', 'numeric', 'min:0'],
            'sale_price_per_box' => $canManagePricing
                ? [Rule::requiredIf(fn () => (bool) $request->boolean('has_box_presentation')), 'nullable', 'numeric', 'min:0']
                : ['nullable', 'numeric', 'min:0'],
            'cost_per_package' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_package_presentation')), 'nullable', 'numeric', 'min:0'],
            'sale_price_per_package' => $canManagePricing
                ? [Rule::requiredIf(fn () => (bool) $request->boolean('has_package_presentation')), 'nullable', 'numeric', 'min:0']
                : ['nullable', 'numeric', 'min:0'],
            'piece_pricing_mode' => ['sometimes', Rule::in(['manual', 'percentage'])],
            'box_pricing_mode' => ['sometimes', Rule::in(['manual', 'percentage'])],
            'piece_margin_percentage' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'box_margin_percentage' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'allow_low_margin' => ['nullable', 'boolean'],
            'entry_date' => ['required', 'date'],
            'active' => ['boolean'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['exists:branches,id'],
        ]);

        $data['has_box_presentation'] = $request->boolean('has_box_presentation');
        $data['has_package_presentation'] = $request->boolean('has_package_presentation');
        if ($data['has_package_presentation'] && $data['has_box_presentation']) {
            $data['pieces_per_box'] = $data['pieces_per_package'] * $data['packages_per_box'];
            if ($data['pieces_per_box'] > 100000) {
                throw ValidationException::withMessages(['packages_per_box' => 'Una caja no puede representar más de 100,000 piezas.']);
            }
        }
        $data['min_stock'] = $this->minimumStockBaseQuantity($data);
        $data['search_aliases'] = $this->normalizeSearchAliases($data['search_aliases'] ?? []);

        $this->resolvePresentationPricing($data, $canManagePricing);

        if ($data['inventory_unit'] === 'kg' && ($data['has_box_presentation'] || $data['has_package_presentation'])) {
            throw ValidationException::withMessages([
                'has_box_presentation' => 'La presentación por caja solo aplica a productos inventariados por pieza.',
            ]);
        }

        $data['category_id'] = $this->resolveCategoryId($data);

        $barcodes = collect($data['barcodes'] ?? [])
            ->filter(fn ($code) => filled($code))
            ->values();
        $reusableDeletedProduct = $this->resolveReusableDeletedProduct($barcodes);

        $requestedBranchIds = collect($data['branch_ids'] ?? [])
            ->push($branch->id)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $this->abortIfAnyBranchIsInaccessible($request, $requestedBranchIds);

        $imagePath = null;

        if ($request->hasFile('image')) {
            $imagePath = $request->file('image')->store('products', self::PRODUCT_IMAGE_PRIVATE_DISK);
        }

        $uploadedGalleryImages = $this->storeUploadedGalleryImages($request);
        $removedImagePaths = [];

        $previousImagePath = $reusableDeletedProduct?->image;

        try {
            $product = $this->persistProductChange(function () use ($data, $imagePath, $uploadedGalleryImages, $request, $barcodes, $requestedBranchIds, $reusableDeletedProduct, &$removedImagePaths) {
                $product = $reusableDeletedProduct
                    ? Product::withTrashed()->lockForUpdate()->findOrFail($reusableDeletedProduct->id)
                    : new Product;
                $activityAction = $product->exists ? 'restored' : 'created';

                if ($reusableDeletedProduct && ! $product->trashed()) {
                    throw ValidationException::withMessages([
                        'barcodes.0' => 'Otra persona ya reactivó este producto. Consulta la información actual antes de volver a registrarlo.',
                    ]);
                }

                if ($product->trashed()) {
                    $product->catalog_version++;
                    $product->restore();
                }

                $product->fill([
                    'name' => $data['name'],
                    'search_aliases' => $data['search_aliases'],
                    'description' => null,
                    'image' => $imagePath ?? ($product->exists ? $product->image : null),
                    'cost' => $data['cost'],
                    'sale_price' => $data['sale_price'],
                    'piece_pricing_mode' => $data['piece_pricing_mode'],
                    'box_pricing_mode' => $data['box_pricing_mode'],
                    'piece_margin_percentage' => $data['piece_margin_percentage'],
                    'box_margin_percentage' => $data['box_margin_percentage'],
                    'margin_percentage' => $data['margin_percentage'],
                    'unit' => $data['inventory_unit'],
                    'inventory_unit' => $data['inventory_unit'],
                    'has_box_presentation' => (bool) $data['has_box_presentation'],
                    'inventory_quantity_mode' => 'base',
                    'pieces_per_box' => $data['has_box_presentation'] ? $data['pieces_per_box'] : null,
                    'has_package_presentation' => (bool) $data['has_package_presentation'],
                    'pieces_per_package' => $data['has_package_presentation'] ? $data['pieces_per_package'] : null,
                    'packages_per_box' => $data['has_box_presentation'] && $data['has_package_presentation'] ? $data['packages_per_box'] : null,
                    'cost_per_piece' => $data['cost_per_piece'],
                    'sale_price_per_piece' => $data['sale_price_per_piece'],
                    'cost_per_box' => $data['has_box_presentation'] ? $data['cost_per_box'] : null,
                    'sale_price_per_box' => $data['has_box_presentation'] ? $data['sale_price_per_box'] : null,
                    'cost_per_package' => $data['has_package_presentation'] ? $data['cost_per_package'] : null,
                    'sale_price_per_package' => $data['has_package_presentation'] ? $data['sale_price_per_package'] : null,
                    'category_id' => $data['category_id'],
                    'active' => $data['active'] ?? true,
                ]);
                $product->save();

                $removedImagePaths = $this->synchronizeProductImageGallery(
                    $product,
                    $request,
                    $uploadedGalleryImages,
                    $imagePath,
                );

                $this->syncProductBarcodes($product, $barcodes);

                foreach ($requestedBranchIds as $branchId) {
                    $this->activateProductForBranch($product, $branchId, [
                        ...$data,
                        'stock' => $data['stock'] ?? 0,
                    ]);
                }

                app(InventoryOutbox::class)->productChanged(
                    $activityAction,
                    $product->id,
                    $requestedBranchIds->all(),
                    $activityAction === 'restored' ? 'reactivó' : 'creó',
                    'el producto',
                    $product->name,
                );

                return $product;
            });
        } catch (Throwable $exception) {
            $this->deleteProductImage($imagePath);
            foreach ($uploadedGalleryImages as $path) {
                $this->deleteProductImage($path);
            }
            throw $exception;
        }

        foreach (array_unique($removedImagePaths) as $path) {
            $this->deleteProductImage($path);
        }

        return back()->with('success', 'Producto creado correctamente');
    }

    public function update(Request $request, Branch $branch, Product $product)
    {
        $this->abortIfUserCannotAccessBranch($request, $branch);
        $canManagePricing = $this->canManagePricing($request);
        $this->normalizeProductPayload($request);

        $data = $request->validate([
            'barcodes' => ['nullable', 'array'],
            'barcodes.*' => ['nullable', 'string', 'max:100', 'distinct'],
            'inventory_unit' => ['required', Rule::in(['pza', 'kg'])],
            'has_box_presentation' => ['nullable', 'boolean'],
            'has_package_presentation' => ['nullable', 'boolean'],
            'pieces_per_box' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_box_presentation') && ! (bool) $request->boolean('has_package_presentation')), 'nullable', 'integer', 'min:2', 'max:999'],
            'pieces_per_package' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_package_presentation')), 'nullable', 'integer', 'min:2', 'max:999'],
            'packages_per_box' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_box_presentation') && (bool) $request->boolean('has_package_presentation')), 'nullable', 'integer', 'min:2', 'max:999'],
            'name' => ['required', 'string', 'max:255', 'regex:/^[^\p{C}]+$/u'],
            'search_aliases' => ['nullable', 'array', 'max:30'],
            'search_aliases.*' => ['nullable', 'string', 'max:60', 'regex:/^[^\p{C}]+$/u', 'distinct:ignore_case'],
            'image' => ['nullable', 'image', 'max:2048'],
            'images' => ['nullable', 'array', 'max:8'],
            'images.*' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'image_order' => ['nullable', 'array', 'max:8'],
            'image_order.*' => ['string', 'max:100', 'distinct'],
            'has_gallery_images' => ['nullable', 'boolean'],
            'min_stock' => $this->minimumStockRules((string) $request->input('inventory_unit')),
            'product_department_id' => ['nullable', 'required_with:category_name', 'exists:product_departments,id'],
            'category_id' => ['nullable', 'required_without:category_name', 'exists:categories,id'],
            'category_name' => ['nullable', 'required_without:category_id', 'string', 'max:255'],
            'cost_per_piece' => ['required', 'numeric', 'min:0'],
            'sale_price_per_piece' => $canManagePricing
                ? ['required', 'numeric', 'min:0']
                : ['nullable', 'numeric', 'min:0'],
            'cost_per_box' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_box_presentation')), 'nullable', 'numeric', 'min:0'],
            'sale_price_per_box' => $canManagePricing
                ? [Rule::requiredIf(fn () => (bool) $request->boolean('has_box_presentation')), 'nullable', 'numeric', 'min:0']
                : ['nullable', 'numeric', 'min:0'],
            'cost_per_package' => [Rule::requiredIf(fn () => (bool) $request->boolean('has_package_presentation')), 'nullable', 'numeric', 'min:0'],
            'sale_price_per_package' => $canManagePricing
                ? [Rule::requiredIf(fn () => (bool) $request->boolean('has_package_presentation')), 'nullable', 'numeric', 'min:0']
                : ['nullable', 'numeric', 'min:0'],
            'piece_pricing_mode' => ['sometimes', Rule::in(['manual', 'percentage'])],
            'box_pricing_mode' => ['sometimes', Rule::in(['manual', 'percentage'])],
            'piece_margin_percentage' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'box_margin_percentage' => ['nullable', 'numeric', 'min:0', 'max:999999'],
            'allow_low_margin' => ['nullable', 'boolean'],
            'entry_date' => ['required', 'date'],
            'active' => ['boolean'],
            'branch_ids' => ['nullable', 'array'],
            'branch_ids.*' => ['exists:branches,id'],
        ]);

        $data['has_box_presentation'] = $request->boolean('has_box_presentation');
        $data['has_package_presentation'] = $request->boolean('has_package_presentation');
        if ($data['has_package_presentation'] && $data['has_box_presentation']) {
            $data['pieces_per_box'] = $data['pieces_per_package'] * $data['packages_per_box'];
            if ($data['pieces_per_box'] > 100000) {
                throw ValidationException::withMessages(['packages_per_box' => 'Una caja no puede representar más de 100,000 piezas.']);
            }
        }
        $data['min_stock'] = $this->minimumStockBaseQuantity($data);
        $data['search_aliases'] = $this->normalizeSearchAliases($data['search_aliases'] ?? []);

        $this->resolvePresentationPricing($data, $canManagePricing, $product);

        if ($data['inventory_unit'] === 'kg' && ($data['has_box_presentation'] || $data['has_package_presentation'])) {
            throw ValidationException::withMessages([
                'has_box_presentation' => 'La presentación por caja solo aplica a productos inventariados por pieza.',
            ]);
        }

        $data['category_id'] = $this->resolveCategoryId($data);

        $barcodes = collect($data['barcodes'] ?? [])
            ->filter(fn ($code) => filled($code))
            ->values();
        $this->assertBarcodesAreAvailableForProduct($barcodes, $product->id);

        $branchIds = collect($data['branch_ids'] ?? [])
            ->push($branch->id)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $this->abortIfAnyBranchIsInaccessible($request, $branchIds);
        $editableBranchIds = $branchIds;

        $previousBranchIds = BranchProduct::where('product_id', $product->id)
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->values();
        $preservedBranchIds = $previousBranchIds
            ->reject(fn (int $branchId) => $request->user()->hasBranchAccess($branchId));
        $branchIds = $branchIds->merge($preservedBranchIds)->unique()->values();

        $currentBarcodes = $product->barcodes()->orderBy('id')->pluck('code')->values();
        $isLegacyPresentationProduct = $product->inventory_quantity_mode === 'legacy_presentation';
        $storageUnit = $isLegacyPresentationProduct
            ? $product->unit
            : $data['inventory_unit'];

        if ($isLegacyPresentationProduct) {
            // The historical stock is still expressed as boxes. Its legacy
            // price fields remain unchanged until the inventory migration.
            $data['cost'] = $product->cost;
            $data['sale_price'] = $product->sale_price;
            $data['margin_percentage'] = $product->margin_percentage;
        }

        $hasGalleryPayload = $request->boolean('has_gallery_images') || $request->has('image_order');
        $currentImageOrder = $product->images()->orderBy('position')->orderBy('id')
            ->pluck('id')->map(fn ($id) => 'stored:'.$id)->all();
        $galleryChanged = $request->hasFile('images')
            || ($hasGalleryPayload && ($currentImageOrder !== $request->input('image_order', [])
                || ($currentImageOrder === [] && filled($product->image))));

        $changesGlobalProduct = $request->hasFile('image')
            || $galleryChanged
            || $request->hasFile('images')
            || ($product->piece_pricing_mode ?? 'manual') !== $data['piece_pricing_mode']
            || ($product->box_pricing_mode ?? 'manual') !== $data['box_pricing_mode']
            || $product->piece_margin_percentage != $data['piece_margin_percentage']
            || $product->box_margin_percentage != $data['box_margin_percentage']
            || (string) $product->name !== (string) $data['name']
            || array_values($product->search_aliases ?? []) !== $data['search_aliases']
            || (int) $product->category_id !== (int) $data['category_id']
            || (float) $product->cost_per_piece !== (float) $data['cost_per_piece']
            || (float) $product->sale_price_per_piece !== (float) $data['sale_price_per_piece']
            || (float) $product->cost_per_box !== (float) ($data['has_box_presentation'] ? $data['cost_per_box'] : 0)
            || (float) $product->sale_price_per_box !== (float) ($data['has_box_presentation'] ? $data['sale_price_per_box'] : 0)
            || (string) $product->inventory_unit !== (string) $data['inventory_unit']
            || (bool) $product->has_box_presentation !== (bool) $data['has_box_presentation']
            || (bool) $product->has_package_presentation !== (bool) $data['has_package_presentation']
            || (int) $product->pieces_per_box !== (int) ($data['has_box_presentation'] ? $data['pieces_per_box'] : 0)
            || (int) $product->pieces_per_package !== (int) ($data['has_package_presentation'] ? $data['pieces_per_package'] : 0)
            || (int) $product->packages_per_box !== (int) ($data['has_box_presentation'] && $data['has_package_presentation'] ? $data['packages_per_box'] : 0)
            || (float) $product->cost_per_package !== (float) ($data['has_package_presentation'] ? $data['cost_per_package'] : 0)
            || (float) $product->sale_price_per_package !== (float) ($data['has_package_presentation'] ? $data['sale_price_per_package'] : 0)
            || (bool) $product->active !== (bool) ($data['active'] ?? true)
            || $currentBarcodes->all() !== $barcodes->all();

        if ($changesGlobalProduct && $preservedBranchIds->isNotEmpty()) {
            return back()->withErrors([
                'product' => 'No puedes modificar los datos globales de un producto asignado a sucursales sin acceso.',
            ]);
        }

        $blockedRetirements = BranchProduct::query()
            ->with('branch:id,name')
            ->where('product_id', $product->id)
            ->whereNotIn('branch_id', $branchIds->all())
            ->get()
            ->filter(fn (BranchProduct $branchProduct) => $this->hasProtectedInventory($branchProduct));

        if ($blockedRetirements->isNotEmpty()) {
            return back()->withErrors([
                'branch_ids' => $this->protectedInventoryMessage($blockedRetirements),
            ]);
        }

        $previousImagePath = $product->image;
        $newImagePath = $request->hasFile('image')
            ? $request->file('image')->store('products', self::PRODUCT_IMAGE_PRIVATE_DISK)
            : $previousImagePath;
        $uploadedGalleryImages = $this->storeUploadedGalleryImages($request);
        $removedImagePaths = [];

        try {
            $this->persistProductChange(function () use ($request, $data, $product, $barcodes, $branchIds, $editableBranchIds, $previousBranchIds, $newImagePath, $uploadedGalleryImages, $storageUnit, $isLegacyPresentationProduct, &$removedImagePaths) {

                $product = $this->lockCatalogVersion($request, $product);
                $this->assertRetirementsHaveNoInventory($product, $branchIds->all(), 'branch_ids');

                $product->fill([
                    'name' => $data['name'],
                    'search_aliases' => $data['search_aliases'],
                    'image' => $newImagePath,
                    'category_id' => $data['category_id'],
                    'cost' => $data['cost'],
                    'sale_price' => $data['sale_price'],
                    'piece_pricing_mode' => $data['piece_pricing_mode'],
                    'box_pricing_mode' => $data['box_pricing_mode'],
                    'piece_margin_percentage' => $data['piece_margin_percentage'],
                    'box_margin_percentage' => $data['box_margin_percentage'],
                    'margin_percentage' => $data['margin_percentage'],
                    'unit' => $storageUnit,
                    'inventory_unit' => $data['inventory_unit'],
                    'has_box_presentation' => (bool) $data['has_box_presentation'],
                    'inventory_quantity_mode' => $isLegacyPresentationProduct ? 'legacy_presentation' : 'base',
                    'pieces_per_box' => $data['has_box_presentation'] ? $data['pieces_per_box'] : null,
                    'has_package_presentation' => (bool) $data['has_package_presentation'],
                    'pieces_per_package' => $data['has_package_presentation'] ? $data['pieces_per_package'] : null,
                    'packages_per_box' => $data['has_box_presentation'] && $data['has_package_presentation'] ? $data['packages_per_box'] : null,
                    'cost_per_piece' => $data['cost_per_piece'],
                    'sale_price_per_piece' => $data['sale_price_per_piece'],
                    'cost_per_box' => $data['has_box_presentation'] ? $data['cost_per_box'] : null,
                    'sale_price_per_box' => $data['has_box_presentation'] ? $data['sale_price_per_box'] : null,
                    'cost_per_package' => $data['has_package_presentation'] ? $data['cost_per_package'] : null,
                    'sale_price_per_package' => $data['has_package_presentation'] ? $data['sale_price_per_package'] : null,
                    'active' => $data['active'] ?? true,
                ]);

                // La versión también cambia si solo se editaron códigos o sucursales.
                $product->catalog_version++;
                $product->save();

                $removedImagePaths = $this->synchronizeProductImageGallery(
                    $product,
                    $request,
                    $uploadedGalleryImages,
                    $request->hasFile('image') ? $newImagePath : null,
                );

                $this->syncProductBarcodes($product, $barcodes);

                foreach ($editableBranchIds as $branchId) {
                    $this->activateProductForBranch($product, $branchId, $data);
                }

                BranchProduct::where('product_id', $product->id)
                    ->whereNotIn('branch_id', $branchIds->all())
                    ->update([
                        'status' => BranchProduct::STATUS_INACTIVE,
                    ]);

                app(InventoryOutbox::class)->productChanged(
                    'updated',
                    $product->id,
                    $previousBranchIds->merge($branchIds)->unique()->values()->all(),
                    'actualizó',
                    'el producto',
                    $product->name,
                );

                return $branchIds->all();
            });
        } catch (Throwable $exception) {
            if ($newImagePath !== $previousImagePath) {
                $this->deleteProductImage($newImagePath);
            }
            foreach ($uploadedGalleryImages as $path) {
                $this->deleteProductImage($path);
            }
            throw $exception;
        }

        foreach (array_unique($removedImagePaths) as $path) {
            $this->deleteProductImage($path);
        }

        return back()->with('success', 'Producto actualizado correctamente');
    }

    public function destroy(Request $request, Branch $branch, Product $product)
    {
        $this->abortIfUserCannotAccessBranch($request, $branch);

        $data = $request->validate([
            'delete_globally' => ['nullable', 'boolean'],
        ]);

        $deleteGlobally = (bool) ($data['delete_globally'] ?? false);

        if ($deleteGlobally && ! $request->user()?->hasPermission(SystemPermission::BRANCHES_ACCESS_ALL)) {
            abort(403, 'Solo un usuario con acceso global a sucursales puede eliminar el producto globalmente.');
        }
        $branchProduct = BranchProduct::query()
            ->where('branch_id', $branch->id)
            ->where('product_id', $product->id)
            ->firstOrFail();

        $productName = $product->name;

        if (! $deleteGlobally) {
            if ($this->hasProtectedInventory($branchProduct)) {
                return back()->withErrors([
                    'product' => 'No se puede retirar este producto de la sucursal porque todavia tiene stock o lotes vigentes.',
                ]);
            }

            $this->persistProductChange(function () use ($request, $product, $branchProduct, $branch, $productName) {
                $product = $this->lockCatalogVersion($request, $product);
                $lockedBranchProduct = BranchProduct::query()->whereKey($branchProduct->id)->lockForUpdate()->firstOrFail();

                if ($this->hasProtectedInventory($lockedBranchProduct)) {
                    throw ValidationException::withMessages([
                        'product' => 'No se puede retirar este producto porque el inventario cambio mientras confirmabas la operacion.',
                    ]);
                }

                $lockedBranchProduct->delete();
                $product->catalog_version++;
                $product->save();

                app(InventoryOutbox::class)->productChanged(
                    'deleted', $product->id, [$branch->id], 'retiro',
                    'el producto de la sucursal', "{$productName} ({$branch->name})",
                );
            });

            return back()->with('success', "Producto retirado de {$branch->name} correctamente");
        }

        $branchProducts = BranchProduct::query()
            ->with('branch:id,name')
            ->where('product_id', $product->id)
            ->get();

        $blockedRetirements = $branchProducts
            ->filter(fn (BranchProduct $branchProduct) => $this->hasProtectedInventory($branchProduct));

        if ($blockedRetirements->isNotEmpty()) {
            return back()->withErrors([
                'product' => $this->protectedInventoryMessage($blockedRetirements),
            ]);
        }

        $branchIds = $branchProducts
            ->pluck('branch_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        $this->persistProductChange(function () use ($request, $product, $branchIds, $productName) {
            $product = $this->lockCatalogVersion($request, $product);
            $this->assertRetirementsHaveNoInventory($product, [], 'product');
            $product->catalog_version++;
            $product->save();
            // La eliminacion global retira el producto maestro y sus asignaciones.
            $product->branchProducts()->delete();
            $product->barcodes()->delete();
            $product->delete();

            app(InventoryOutbox::class)->productChanged(
                'deleted', $product->id, $branchIds, 'eliminó', 'el producto', $productName,
            );
        });

        return back()->with('success', 'Producto eliminado de todas las sucursales correctamente');
    }

    private function activateProductForBranch(Product $product, int $branchId, array $data): BranchProduct
    {
        $branchProduct = BranchProduct::withTrashed()->firstOrNew([
            'branch_id' => $branchId,
            'product_id' => $product->id,
        ]);
        $isNewAssignment = ! $branchProduct->exists;

        if ($branchProduct->exists && $branchProduct->trashed()) {
            $branchProduct->restore();
        }

        if ($isNewAssignment) {
            $branchProduct->stock = $data['stock'] ?? 0;
            $branchProduct->tracks_batches = false;
            $branchProduct->tracks_expiration = false;
            $branchProduct->entry_date = $data['entry_date'] ?? now()->toDateString();
        }

        $branchProduct->min_stock = $data['min_stock'] ?? 0;
        $branchProduct->status = BranchProduct::STATUS_ACTIVE;
        $branchProduct->save();

        return $branchProduct;
    }

    private function lockCatalogVersion(Request $request, Product $product): Product
    {
        $data = $request->validate([
            'catalog_version' => ['required', 'integer', 'min:1'],
            'record_version' => ['required', 'date'],
        ], [
            'catalog_version.required' => 'Vuelve a abrir el producto para consultar su información actual antes de guardar.',
            'record_version.required' => 'Vuelve a abrir el producto para consultar su información actual antes de guardar.',
        ]);

        $current = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

        if ($current->catalog_version !== (int) $data['catalog_version']
            || ! $current->updated_at?->equalTo($request->date('record_version'))) {
            throw ValidationException::withMessages([
                'catalog_version' => 'Otra persona modificó este producto. Tus datos siguen en el formulario; consulta la información actual antes de volver a guardar.',
            ]);
        }

        return $current;
    }

    private function assertRetirementsHaveNoInventory(Product $product, array $keptBranchIds, string $errorField): void
    {
        // Reservar también las sucursales conservadas mantiene el orden de los movimientos.
        $inventories = BranchProduct::query()
            ->with('branch:id,name')
            ->where('product_id', $product->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $retirements = $inventories->reject(fn (BranchProduct $inventory) => in_array((int) $inventory->branch_id, $keptBranchIds, true));
        $blocked = $retirements->filter(fn (BranchProduct $branchProduct) => $this->hasProtectedInventory($branchProduct));

        if ($blocked->isNotEmpty()) {
            throw ValidationException::withMessages([
                $errorField => $this->protectedInventoryMessage($blocked),
            ]);
        }
    }

    private function persistProductChange(\Closure $operation): mixed
    {
        $committed = false;
        $result = null;

        try {
            return app(InventoryBackgroundContext::class)->run(function () use ($operation, &$committed, &$result) {
                return DB::transaction(function () use ($operation, &$committed, &$result) {
                    // Registrar primero permite reconocer errores de observadores posteriores al commit.
                    DB::afterCommit(function () use (&$committed): void {
                        $committed = true;
                    });

                    return $result = $operation();
                });
            });
        } catch (Throwable $exception) {
            if (! $committed) {
                throw $exception;
            }

            report($exception);

            return $result;
        }
    }

    private function resolveReusableDeletedProduct($barcodes): ?Product
    {
        if ($barcodes->isEmpty()) {
            return null;
        }

        $matchingBarcodes = Barcode::withTrashed()
            ->with(['product' => fn ($query) => $query->withTrashed()])
            ->whereIn('code', $barcodes->all())
            ->get();

        $activeBarcode = $matchingBarcodes->first(function (Barcode $barcode) {
            return ! $barcode->trashed() && ! $barcode->product?->trashed();
        });

        if ($activeBarcode) {
            throw ValidationException::withMessages([
                $this->barcodeErrorField($barcodes, $activeBarcode->code) => $this->barcodeAlreadyInUseMessage($activeBarcode),
            ]);
        }

        $blockedBarcode = $matchingBarcodes->first(function (Barcode $barcode) {
            return ! $barcode->product?->trashed();
        });

        if ($blockedBarcode) {
            throw ValidationException::withMessages([
                $this->barcodeErrorField($barcodes, $blockedBarcode->code) => 'Este código de barras pertenece a un producto activo. Reactívalo desde la edición del producto.',
            ]);
        }

        $deletedProductIds = $matchingBarcodes
            ->filter(fn (Barcode $barcode) => $barcode->product?->trashed())
            ->pluck('product_id')
            ->filter()
            ->unique()
            ->values();

        if ($deletedProductIds->count() > 1) {
            throw ValidationException::withMessages([
                'barcodes.0' => 'Estos códigos pertenecen a productos eliminados diferentes. Registra solo los códigos del mismo producto.',
            ]);
        }

        if ($deletedProductIds->isEmpty()) {
            return null;
        }

        return Product::withTrashed()->find($deletedProductIds->first());
    }

    private function assertBarcodesAreAvailableForProduct($barcodes, int $productId): void
    {
        if ($barcodes->isEmpty()) {
            return;
        }

        $conflictingBarcode = Barcode::withTrashed()
            ->with(['product' => fn ($query) => $query->withTrashed()])
            ->whereIn('code', $barcodes->all())
            ->where('product_id', '!=', $productId)
            ->get()
            ->first(fn (Barcode $barcode) => ! $barcode->trashed() || ! $barcode->product?->trashed());

        if (! $conflictingBarcode) {
            return;
        }

        throw ValidationException::withMessages([
            $this->barcodeErrorField($barcodes, $conflictingBarcode->code) => $this->barcodeAlreadyInUseMessage($conflictingBarcode),
        ]);
    }

    private function syncProductBarcodes(Product $product, $barcodes): void
    {
        $codes = $barcodes->values();
        $existingBarcodes = Barcode::withTrashed()
            ->where('product_id', $product->id)
            ->get()
            ->keyBy('code');

        $staleBarcodeQuery = Barcode::withTrashed()
            ->where('product_id', $product->id)
            ->when($codes->isNotEmpty(), fn ($query) => $query->whereNotIn('code', $codes->all()));

        $staleBarcodeQuery->get()
            ->each
            ->forceDelete();

        foreach ($codes as $index => $code) {
            $barcode = $existingBarcodes->get($code) ?? new Barcode([
                'product_id' => $product->id,
                'code' => $code,
            ]);

            if ($barcode->exists && $barcode->trashed()) {
                $barcode->restore();
            }

            $barcode->fill([
                'product_id' => $product->id,
                'code' => $code,
                'type' => $index === 0 ? 'PRINCIPAL' : 'ALTERNO',
                'base_quantity' => 1,
                'active' => true,
            ]);
            $barcode->save();
        }
    }

    private function barcodeErrorField($barcodes, string $code): string
    {
        $index = $barcodes->search(fn ($barcode) => (string) $barcode === (string) $code);

        return 'barcodes.'.($index === false ? 0 : $index);
    }

    private function barcodeAlreadyInUseMessage(Barcode $barcode): string
    {
        $productName = $barcode->product?->name;

        return $productName
            ? "Este código de barras ya pertenece a {$productName}."
            : 'Este código de barras ya pertenece a otro producto.';
    }

    private function normalizeProductPayload(Request $request): void
    {
        $normalized = [];

        if (! $request->filled('inventory_unit') && $request->filled('unit')) {
            $normalized['inventory_unit'] = match (mb_strtolower((string) $request->input('unit'))) {
                'kg', 'kilo', 'kilos', 'kilogramo', 'kilogramos' => 'kg',
                default => 'pza',
            };
        }

        if (! $request->filled('cost_per_piece') && $request->filled('cost')) {
            $normalized['cost_per_piece'] = $request->input('cost');
        }

        if (! $request->filled('sale_price_per_piece') && $request->filled('sale_price')) {
            $normalized['sale_price_per_piece'] = $request->input('sale_price');
        }

        if ($normalized !== []) {
            $request->merge($normalized);
        }
    }

    private function normalizeSearchAliases(array $aliases): array
    {
        return collect($aliases)
            ->filter(fn ($alias) => is_string($alias))
            ->map(function (string $alias) {
                $alias = trim($alias);

                return preg_replace('/\s+/u', ' ', $alias) ?? $alias;
            })
            ->filter()
            ->unique(fn (string $alias) => mb_strtolower($alias))
            ->values()
            ->all();
    }

    private function abortIfAnyBranchIsInaccessible(Request $request, $branchIds): void
    {
        $hasInaccessibleBranch = collect($branchIds)
            ->contains(fn ($branchId) => ! $request->user()?->hasBranchAccess((int) $branchId));

        abort_if($hasInaccessibleBranch, 403, 'No tienes acceso a una de las sucursales seleccionadas.');
    }

    private function hasProtectedInventory(BranchProduct $branchProduct): bool
    {
        if ((float) $branchProduct->stock !== 0.0) {
            return true;
        }

        return $branchProduct->batches()
            ->where(function ($query) {
                $query
                    ->where('quantity', '!=', 0)
                    ->orWhere('status', ProductBatch::STATUS_ACTIVE);
            })
            ->exists();
    }

    private function protectedInventoryMessage($branchProducts): string
    {
        $branchNames = $branchProducts
            ->map(fn (BranchProduct $branchProduct) => $branchProduct->branch?->name)
            ->filter()
            ->unique()
            ->values()
            ->implode(', ');

        $suffix = $branchNames ? " Sucursales afectadas: {$branchNames}." : '';

        return "No se puede retirar el producto porque todavia tiene stock o lotes vigentes.{$suffix}";
    }

    private function resolveImageDisk(?string $path): ?string
    {
        if (! $path) {
            return null;
        }

        foreach ([self::PRODUCT_IMAGE_PRIVATE_DISK, self::PRODUCT_IMAGE_LEGACY_DISK] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    /**
     * Guarda primero los archivos nuevos y devuelve una llave temporal para
     * poder mezclarlos después con las fotografías que ya existían.
     */
    private function storeUploadedGalleryImages(Request $request): array
    {
        $storedImages = [];

        foreach ($request->file('images', []) as $key => $image) {
            $storedImages[(string) $key] = $image->store('products', self::PRODUCT_IMAGE_PRIVATE_DISK);
        }

        return $storedImages;
    }

    /**
     * Mantiene la galería y products.image alineadas. Esta última conserva la
     * primera fotografía para no romper las pantallas que todavía leen un solo
     * campo de imagen.
     *
     * @return array<int, string> rutas que ya no pertenecen al producto
     */
    private function synchronizeProductImageGallery(Product $product, Request $request, array $uploadedImages, ?string $legacyImagePath = null): array
    {
        $hasGalleryPayload = $request->boolean('has_gallery_images') || $request->has('image_order');

        if (! $hasGalleryPayload && ! $legacyImagePath) {
            return [];
        }

        $currentImages = $product->images()->get()->keyBy('id');
        $orderedImages = [];

        if ($hasGalleryPayload) {
            foreach ($request->input('image_order', []) as $entry) {
                if (preg_match('/^stored:(\d+)$/', (string) $entry, $matches)) {
                    $storedImage = $currentImages->get((int) $matches[1]);

                    if (! $storedImage) {
                        throw ValidationException::withMessages([
                            'image_order' => 'Una de las imágenes ya no pertenece a este producto. Actualiza la pantalla e inténtalo de nuevo.',
                        ]);
                    }

                    $orderedImages[] = ['id' => $storedImage->id, 'path' => $storedImage->path];
                    continue;
                }

                if (preg_match('/^new:(.+)$/', (string) $entry, $matches) && isset($uploadedImages[$matches[1]])) {
                    $orderedImages[] = ['id' => null, 'path' => $uploadedImages[$matches[1]]];
                    continue;
                }

                throw ValidationException::withMessages([
                    'image_order' => 'El orden de las imágenes no es válido. Actualiza la pantalla e inténtalo de nuevo.',
                ]);
            }

            $newImagesInOrder = collect($orderedImages)->whereNull('id')->count();
            if ($newImagesInOrder !== count($uploadedImages)) {
                throw ValidationException::withMessages([
                    'image_order' => 'Todas las imágenes nuevas deben formar parte del carrusel.',
                ]);
            }
        } elseif ($legacyImagePath) {
            $orderedImages[] = ['id' => null, 'path' => $legacyImagePath];
        }

        $keptImageIds = collect($orderedImages)->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
        $removedImages = $currentImages->reject(fn (ProductImage $image) => in_array($image->id, $keptImageIds, true));
        $pathsStillInUse = collect($orderedImages)->pluck('path')->all();

        if ($currentImages->isNotEmpty()) {
            // Evita colisiones temporales con la llave única product_id + position.
            $product->images()->update(['position' => DB::raw('position + 100')]);
        }

        foreach ($orderedImages as $index => $image) {
            if ($image['id']) {
                $product->images()->whereKey($image['id'])->update(['position' => $index + 1]);
                continue;
            }

            $product->images()->create([
                'path' => $image['path'],
                'position' => $index + 1,
            ]);
        }

        if ($removedImages->isNotEmpty()) {
            $product->images()->whereKey($removedImages->keys()->all())->delete();
        }

        $previousImagePath = $product->image;
        $product->image = $orderedImages[0]['path'] ?? null;
        $product->save();

        $removedPaths = $removedImages->pluck('path')->all();
        if ($previousImagePath && ! in_array($previousImagePath, $pathsStillInUse, true)) {
            $removedPaths[] = $previousImagePath;
        }

        return array_values(array_unique($removedPaths));
    }

    private function deleteProductImage(?string $path): void
    {
        $disk = $this->resolveImageDisk($path);

        if ($disk) {
            Storage::disk($disk)->delete($path);
        }
    }

    private function minimumStockRules(string $unit): array
    {
        if ($unit === 'kg') {
            return ['nullable', 'numeric', 'decimal:0,3', 'min:0', 'max:999.999'];
        }

        return ['nullable', 'integer', 'min:0', 'max:999'];
    }

    private function minimumStockBaseQuantity(array $data): float|int
    {
        $minimum = (float) ($data['min_stock'] ?? 0);

        if (($data['inventory_unit'] ?? 'pza') !== 'pza') {
            return $minimum;
        }

        if (! empty($data['has_box_presentation']) && (int) ($data['pieces_per_box'] ?? 0) >= 2) {
            return (int) $minimum * (int) $data['pieces_per_box'];
        }

        if (! empty($data['has_package_presentation']) && (int) ($data['pieces_per_package'] ?? 0) >= 2) {
            return (int) $minimum * (int) $data['pieces_per_package'];
        }

        return (int) $minimum;
    }

    private function resolveCategoryId(array $data): int
    {
        if (filled($data['category_id'] ?? null)) {
            $category = Category::query()->findOrFail($data['category_id']);

            if (
                filled($data['product_department_id'] ?? null)
                && (int) $category->product_department_id !== (int) $data['product_department_id']
            ) {
                throw ValidationException::withMessages([
                    'category_id' => 'La categoria seleccionada no pertenece al departamento elegido.',
                ]);
            }

            return (int) $category->id;
        }

        $departmentId = (int) ($data['product_department_id'] ?? 0);

        if ($departmentId <= 0) {
            throw ValidationException::withMessages([
                'product_department_id' => 'Selecciona el departamento antes de crear una categoria.',
            ]);
        }

        $categoryName = trim((string) ($data['category_name'] ?? ''));

        $category = Category::firstOrCreate(
            [
                'product_department_id' => $departmentId,
                'name' => $categoryName,
            ],
            [
                'active' => true,
            ],
        );

        return (int) $category->id;
    }

    private function serializeProductRow(BranchProduct $branchProduct, array $branchIds = [], bool $canUseInventoryData = true): array
    {
        $product = $branchProduct->product;
        $imageUrl = $product?->image
            ? route('inventory.products.image', ['product' => $product->id])
            : null;

        $payload = [
            'id' => $product?->id,
            'branch_product_id' => $branchProduct->id,
            'branch_id' => $branchProduct->branch_id,
            'branch_slug' => $branchProduct->branch?->slug,
            'branch_ids' => collect($branchIds)->map(fn ($id) => (int) $id)->values()->all(),
            'barcodes' => $product?->barcodes?->pluck('code')->values() ?? [],
            'barcode' => $product?->barcodes?->first()?->code ?? 'Sin código',
            'unit' => $product?->unit ?? '',
            'inventory_unit' => $product?->inventory_unit ?? ($product?->unit === 'kg' ? 'kg' : 'pza'),
            'pieces_per_box' => $product?->pieces_per_box,
            'pieces_per_package' => $product?->pieces_per_package,
            'packages_per_box' => $product?->packages_per_box,
            'has_box_presentation' => (bool) ($product?->has_box_presentation ?? $product?->unit === 'cj'),
            'has_package_presentation' => (bool) $product?->has_package_presentation,
            'cost_per_package' => $product?->cost_per_package,
            'sale_price_per_package' => $product?->sale_price_per_package,
            'inventory_quantity_mode' => $product?->inventory_quantity_mode ?? 'base',
            'name' => $product?->name ?? 'Producto sin nombre',
            'search_aliases' => $product?->search_aliases ?? [],
            'image' => $imageUrl,
            'image_path' => $product?->image,
            'images' => ($product?->images ?? collect())
                ->map(fn (ProductImage $image) => [
                    'id' => $image->id,
                    'position' => $image->position,
                    'url' => route('inventory.products.images.show', [
                        'product' => $product->id,
                        'productImage' => $image->id,
                    ]),
                ])
                ->values()
                ->all() ?? [],
            'product_department_id' => $product?->category?->product_department_id,
            'product_department_name' => $product?->category?->productDepartment?->name ?? 'Sin departamento',
            'category_id' => $product?->category_id,
            'category_name' => $product?->category?->name ?? 'Sin categoría',
            'category' => $product?->category?->name ?? 'Sin categoría',
            'cost' => $product?->cost ?? 0,
            'cost_per_piece' => $product?->cost_per_piece ?? $product?->cost ?? 0,
            'cost_per_box' => $product?->cost_per_box,
            'piece_pricing_mode' => $product?->piece_pricing_mode ?? 'manual',
            'box_pricing_mode' => $product?->box_pricing_mode ?? 'manual',
            'piece_margin_percentage' => $product?->piece_margin_percentage,
            'box_margin_percentage' => $product?->box_margin_percentage,
            'price' => $product?->sale_price ?? 0,
            'sale_price' => $product?->sale_price ?? 0,
            'salePrice' => $product?->sale_price ?? 0,
            'sale_price_per_piece' => $product?->sale_price_per_piece ?? $product?->sale_price ?? 0,
            'sale_price_per_box' => $product?->sale_price_per_box,
            'margin_percentage' => $product?->margin_percentage
                ?? $this->calculateMarginPercentage($product?->cost ?? 0, $product?->sale_price ?? 0),
            'profit' => number_format(
                ((float) ($product?->sale_price ?? 0)) - ((float) ($product?->cost ?? 0)),
                2
            ),
            'active' => $product?->active ?? true,
            'record_version' => $product?->updated_at?->toJSON(),
            'catalog_version' => $product?->catalog_version,
        ];

        if (! $canUseInventoryData) {
            return $payload;
        }

        return array_merge($payload, [
            'min_stock' => $branchProduct->min_stock ?? 0,
            'status' => $branchProduct->status,
            'tracks_batches' => $branchProduct->tracks_batches,
            'tracks_expiration' => $branchProduct->tracks_expiration,
            'active_batches_count' => (int) ($branchProduct->active_batches_count ?? 0),
            'entry_date' => $branchProduct->entry_date
                ?? optional($branchProduct->created_at)->format('Y-m-d')
                ?? 'Sin fecha',
        ]);
    }
}
