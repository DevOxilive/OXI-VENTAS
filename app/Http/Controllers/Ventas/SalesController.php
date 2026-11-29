<?php

namespace App\Http\Controllers\Ventas;

use App\Events\CreditAccountChanged;
use App\Http\Controllers\Concerns\AuthorizesBranchAccess;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\BranchProduct;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\EmployeeCreditAccount;
use App\Models\EmployeeCreditCharge;
use App\Models\EmployeeCreditPayment;
use App\Models\PaymentMethod;
use App\Models\ProductBatch;
use App\Models\ProductImage;
use App\Models\Sale;
use App\Models\SaleCancellation;
use App\Models\SaleDetail;
use App\Models\StockMovement;
use App\Models\TicketTemplate;
use App\Support\VisualPrintLayout;
use App\Support\HalfPesoRounding;
use App\Models\User;
use App\Search\ProductSearchOptions;
use App\Search\ProductSearchService;
use App\Services\SaleCancellationService;
use App\Services\SalesDailySummaryService;
use App\Services\SaleFolioService;
use App\Services\StockMovementService;
use App\Support\LocalDateTime;
use App\Support\SystemPermission;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class SalesController extends Controller
{
    use AuthorizesBranchAccess;

    public function index(Request $request)
    {
        $user = $request->user()->loadMissing(['branches', 'role']);
        $allowedBranches = $this->allowedBranches($user);
        $selectorMode = $this->shouldShowBranchSelector($request, $user, $allowedBranches);
        $branch = $selectorMode
            ? null
            : $this->resolveBranch($request, $user, $allowedBranches);

        if (! $selectorMode && ! $branch) {
            return $this->redirectToBranchSetup($request, 'punto de venta');
        }

        $nearExpirationProducts = $selectorMode
            ? collect()
            : $this->nearExpirationProducts($branch, 12);

        $ticketTemplate = TicketTemplate::salesTemplate();

        $paymentMethods = $this->allowedPaymentMethods();

        return Inertia::render('Ventas/Home', [
            'selectorMode' => $selectorMode,
            'currentBranch' => $branch ? [
                'id' => $branch->id,
                'name' => $branch->name,
                'slug' => $branch->slug,
                'color' => $branch->color,
            ] : null,
            'branchesDB' => $allowedBranches,
            'productsDB' => [],
            'paymentMethodsDB' => $paymentMethods,
            'defaultPaymentMethodId' => $this->defaultPaymentMethodId($paymentMethods),
            'creditAccounts' => $user->hasPermission('sales.employee-credit.create')
                ? $this->creditAccountOptions()
                : [],
            'nearExpirationAlerts' => $selectorMode
                ? []
                : $this->buildNearExpirationAlerts($nearExpirationProducts)->values(),
            'ticketTemplate' => [
                'id' => $ticketTemplate->id,
                'name' => $ticketTemplate->name,
                'slug' => $ticketTemplate->slug,
                'settings' => VisualPrintLayout::withActive('sales', TicketTemplate::sanitizeSettings($ticketTemplate->settings ?? [])),
            ],
        ]);
    }

    private function creditAccountOptions(): array
    {
        $employees = User::query()
            ->with('employee:id,first_name,last_name,employment_status')
            ->where('is_active', true)
            ->whereNotNull('employee_id')
            ->whereHas('employee', fn ($query) => $query->where('employment_status', '!=', 'Inactivo'))
            ->orderBy('name')
            ->get(['id', 'employee_id', 'name', 'email'])
            ->map(function (User $user): array {
                $employeeName = trim(($user->employee?->first_name ?? '').' '.($user->employee?->last_name ?? ''));
                $displayName = $employeeName ?: $user->name;

                return [
                    'value' => 'employee:'.$user->employee_id,
                    'name' => $user->email ? "Empleado · {$displayName} - {$user->email}" : "Empleado · {$displayName}",
                ];
            })
            ->values();

        $customers = Customer::query()
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'name', 'first_name', 'last_name'])
            ->map(fn (Customer $customer): array => [
                'value' => 'customer:'.$customer->id,
                'name' => 'Cliente · '.$customer->name,
            ]);

        return $employees->concat($customers)->values()->all();
    }

    public function history(Request $request)
    {
        $user = $request->user()->loadMissing(['branches', 'role']);
        $allowedBranches = $this->allowedBranches($user);
        $allowedBranchIds = $allowedBranches->pluck('id')->map(fn ($id) => (int) $id)->values();

        if ($allowedBranchIds->isEmpty()) {
            return $this->redirectToBranchSetup($request, 'historial de ventas');
        }

        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:120'],
            'branch_id' => ['nullable', 'integer'],
            'status' => ['nullable', 'in:completed,cancelled,payment'],
            'payment_method' => ['nullable', 'in:cash,card,credit'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date'],
        ]);

        $branchId = (int) ($filters['branch_id'] ?? 0);
        $branchIds = $branchId > 0 && $allowedBranchIds->contains($branchId)
            ? [$branchId]
            : $allowedBranchIds->all();
        $search = trim((string) ($filters['search'] ?? ''));

        $salesQuery = Sale::query()
            ->with([
                'branch:id,name',
                'employee:id,first_name,last_name',
                'customer:id,name',
                'paymentMethod:id,name',
                'details.product:id,name,inventory_unit,unit',
                'details.product.barcodes:id,product_id,code',
                'details.activeCancellationDetails',
                'creditCharge:id,sale_id,employee_credit_account_id',
                'creditCharge.account.employee:id,first_name,last_name',
                'creditCharge.account.customer:id,name,first_name,last_name',
                'cancellations.cancelledBy:id,name',
                'cancellations.voidedBy:id,name',
                'cancellations.details.product:id,name,inventory_unit,unit',
                'cancellations.details.barcode:id,code',
            ])
            ->whereIn('branch_id', $branchIds)
            ->when(in_array($filters['status'] ?? null, ['completed', 'cancelled'], true), fn ($query) => $query->where('status', $filters['status']))
            ->when($filters['date_from'] ?? null, fn ($query, $date) => $query->where('date', '>=', LocalDateTime::startOfDay($date)))
            ->when($filters['date_to'] ?? null, fn ($query, $date) => $query->where('date', '<=', LocalDateTime::endOfDay($date)))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $productIds = app(ProductSearchService::class)->ids(
                    $search,
                    new ProductSearchOptions(
                        limit: (int) config('product_search.max_results', 10000),
                    ),
                );

                $query->where(function ($subQuery) use ($like, $productIds) {
                    $subQuery
                        ->where('folio', 'like', $like)
                        ->orWhereHas('employee', fn ($employeeQuery) => $employeeQuery
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like));

                    if ($productIds->isNotEmpty()) {
                        $subQuery->orWhereHas('details', fn ($detailQuery) => $detailQuery
                            ->whereIntegerInRaw('product_id', $productIds->all()));
                    }
                });
            })
            ->latest('date');

        if (($filters['status'] ?? '') === 'payment') {
            $sales = collect();
        } else {
            $this->applyHistoryPaymentMethodFilter($salesQuery, $filters['payment_method'] ?? '');
            $sales = $salesQuery->get()->map(fn (Sale $sale) => $this->mapRecentSale($sale));
        }

        $paymentsQuery = EmployeeCreditPayment::query()
            ->with([
                'branch:id,name',
                'paymentMethod:id,name',
                'receivedBy:id,name',
                'account.employee:id,first_name,last_name',
                'account.customer:id,name,first_name,last_name',
                'allocations.charge.sale:id,folio,branch_id',
                'allocations.charge.sale.branch:id,name',
            ])
            ->whereIn('branch_id', $branchIds)
            ->when($filters['date_from'] ?? null, fn ($query, $date) => $query->where('paid_at', '>=', LocalDateTime::startOfDay($date)))
            ->when($filters['date_to'] ?? null, fn ($query, $date) => $query->where('paid_at', '<=', LocalDateTime::endOfDay($date)))
            ->when($search !== '', function ($query) use ($search) {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';
                $query->where(function ($subQuery) use ($like) {
                    $subQuery
                        ->where('folio', 'like', $like)
                        ->orWhereHas('receivedBy', fn ($userQuery) => $userQuery->where('name', 'like', $like))
                        ->orWhereHas('account.employee', fn ($employeeQuery) => $employeeQuery
                            ->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like))
                        ->orWhereHas('account.customer', fn ($customerQuery) => $customerQuery
                            ->where('name', 'like', $like)
                            ->orWhere('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like))
                        ->orWhereHas('allocations.charge.sale', fn ($saleQuery) => $saleQuery->where('folio', 'like', $like));
                });
            });

        $payments = collect();
        if (! in_array($filters['status'] ?? '', ['completed', 'cancelled'], true) && ($filters['payment_method'] ?? '') !== 'credit') {
            $this->applyHistoryPaymentMethodFilter($paymentsQuery, $filters['payment_method'] ?? '');
            $payments = $paymentsQuery->get()->map(fn (EmployeeCreditPayment $payment) => $this->mapRecentPayment($payment));
        }

        $operations = $sales
            ->concat($payments)
            ->sortByDesc(fn (array $operation) => ($operation['date_sort'] ?? '').'|'.($operation['id'] ?? ''))
            ->values();
        $page = LengthAwarePaginator::resolveCurrentPage();
        $sales = new LengthAwarePaginator(
            $operations->forPage($page, 25)->values(),
            $operations->count(),
            25,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        $ticketTemplate = TicketTemplate::salesTemplate();

        return Inertia::render('Ventas/SalesHistory', [
            'sales' => $sales,
            'branchesDB' => $allowedBranches->values(),
            'filters' => [
                'search' => $search,
                'branch_id' => $branchId > 0 ? $branchId : null,
                'status' => $filters['status'] ?? '',
                'payment_method' => $filters['payment_method'] ?? '',
                'date_from' => $filters['date_from'] ?? '',
                'date_to' => $filters['date_to'] ?? '',
            ],
            'ticketTemplate' => [
                'id' => $ticketTemplate->id,
                'name' => $ticketTemplate->name,
                'slug' => $ticketTemplate->slug,
                'settings' => VisualPrintLayout::withActive('sales', TicketTemplate::sanitizeSettings($ticketTemplate->settings ?? [])),
            ],
        ]);
    }

    public function productStocks(Request $request)
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'ids' => ['required', 'array', 'max:500'],
            'ids.*' => ['required', 'integer', 'min:1'],
        ]);
        $branch = $this->resolveBranchById($data['branch_id'], $request->user()->loadMissing(['branches', 'role']));

        return response()->json(['stocks' => BranchProduct::query()
            ->where('branch_id', $branch->id)
            ->whereIntegerInRaw('id', $data['ids'])
            ->get(['id', 'stock'])
            ->map(fn (BranchProduct $item) => ['id' => $item->id, 'stock' => (float) $item->stock])]);
    }

    public function searchProducts(Request $request, ProductSearchService $productSearch)
    {
        $data = $request->validate([
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'search' => ['required', 'string', 'max:100'],
        ]);

        $user = $request->user()->loadMissing(['branches', 'role']);
        $branch = $this->resolveBranchById($data['branch_id'], $user);
        $term = trim($data['search']);

        $products = BranchProduct::query()
            ->with([
                'product:id,name,image,category_id,cost,sale_price,margin_percentage,active,unit,inventory_unit,pieces_per_box,pieces_per_package,has_box_presentation,has_package_presentation,inventory_quantity_mode,cost_per_piece,sale_price_per_piece,cost_per_box,sale_price_per_box,cost_per_package,sale_price_per_package',
                'product.category:id,name',
                'product.barcodes:id,product_id,code',
                'product.images:id,product_id,path,position',
            ])
            ->where('branch_id', $branch->id)
            ->where('status', BranchProduct::STATUS_ACTIVE)
            ->whereHas('product', fn ($query) => $query
                ->where('active', true)
                ->where('inventory_quantity_mode', '!=', 'legacy_presentation'));

        $searchResult = $productSearch->search(
            $term,
            new ProductSearchOptions(
                branchIds: [$branch->id],
                onlyActiveProducts: true,
                onlyActiveBranchProducts: true,
                limit: 50,
                prefilterTextCandidates: true,
                fallbackOnEmpty: true,
                includeDatabaseMatches: true,
            ),
        );
        $productIds = $searchResult->ids;

        if ($productIds->isEmpty()) {
            return response()->json([
                'products' => [],
                'search' => [
                    'is_barcode_query' => $searchResult->isBarcodeQuery,
                    'exact_product_ids' => [],
                ],
            ]);
        }

        $matches = $products
            ->whereIntegerInRaw('branch_products.product_id', $productIds->all())
            ->limit(50)
            ->get();
        $products = $productSearch
            ->sortByRelevance($matches, $productIds)
            ->take(10)
            ->map(fn (BranchProduct $branchProduct) => $this->mapBranchProduct($branchProduct, false))
            ->values();

        return response()->json([
            'products' => $products,
            'search' => [
                'is_barcode_query' => $searchResult->isBarcodeQuery,
                'exact_product_ids' => $searchResult->exactBarcodeIds->all(),
            ],
        ]);
    }

    public function store(
        Request $request,
        StockMovementService $stockService,
        SaleFolioService $folios,
        SalesDailySummaryService $dailySummary,
    )
    {
        $data = $request->validate([
            'branch_id' => ['required', 'exists:branches,id'],
            'cash_box_number' => ['nullable', 'string', 'max:10'],
            'payment_method_id' => ['nullable', 'exists:payment_methods,id'],
            'credit_holder_type' => ['nullable', Rule::in(['employee', 'customer'])],
            'credit_holder_id' => ['nullable', 'integer', 'min:1'],
            'estimated_payment_date' => ['nullable', 'date'],
            'cash_received' => ['required', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.branch_product_id' => ['required', 'exists:branch_products,id'],
            'items.*.product_id' => ['required', 'exists:products,id'],
            'items.*.barcode_id' => ['nullable', 'exists:barcodes,id'],
            'items.*.quantity' => ['required', 'numeric', 'min:0.001'],
            'items.*.presentation' => ['nullable', 'in:piece,package,box'],
            'items.*.unit_price' => ['required', 'numeric', 'min:0'],
            'items.*.original_unit_price' => ['nullable', 'numeric', 'min:0'],
            'items.*.discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'items.*.discount_amount' => ['nullable', 'numeric', 'min:0'],
        ]);

        $user = $request->user()->loadMissing(['branches', 'role']);
        $branch = $this->resolveBranchById($data['branch_id'], $user);
        $isAccountCredit = filled($data['credit_holder_type'] ?? null) || filled($data['credit_holder_id'] ?? null);
        if ($isAccountCredit && (! filled($data['credit_holder_type'] ?? null) || ! filled($data['credit_holder_id'] ?? null))) {
            throw ValidationException::withMessages(['credit_holder_id' => 'Selecciona una persona para registrar la venta a crédito.']);
        }
        if ($isAccountCredit && ! $user->hasPermission('sales.employee-credit.create')) {
            abort(403);
        }

        if ($isAccountCredit) {
            $paymentMethod = PaymentMethod::query()->updateOrCreate(
                ['name' => 'Crédito empleado'],
                ['active' => true]
            );
        } else {
            $paymentMethod = $this->allowedPaymentMethods()
                ->firstWhere('id', (int) ($data['payment_method_id'] ?? 0));
        }

        if (! $paymentMethod) {
            throw ValidationException::withMessages([
                'payment_method_id' => 'La forma de pago debe ser efectivo o pago con tarjeta.',
            ]);
        }

        if (! $user->employee_id) {
            throw ValidationException::withMessages([
                'employee_id' => 'Tu usuario no tiene un empleado asociado para registrar la venta.',
            ]);
        }

        $data['items'] = collect($data['items'])
            ->sortBy(fn (array $item) => (int) $item['branch_product_id'])
            ->values()
            ->all();

        $accountId = null;
        $sale = DB::transaction(function () use ($data, $user, $branch, $paymentMethod, $stockService, $folios, $dailySummary, $isAccountCredit, &$accountId) {
            $creditEmployeeId = null;
            $creditCustomerId = null;

            if ($isAccountCredit && $data['credit_holder_type'] === 'employee') {
                $creditEmployeeId = Employee::query()->whereKey($data['credit_holder_id'])->value('id');
                if (! $creditEmployeeId) {
                    throw ValidationException::withMessages(['credit_holder_id' => 'El empleado seleccionado ya no está disponible.']);
                }
            }

            if ($isAccountCredit && $data['credit_holder_type'] === 'customer') {
                $creditCustomerId = Customer::query()->whereKey($data['credit_holder_id'])->value('id');
                if (! $creditCustomerId) {
                    throw ValidationException::withMessages(['credit_holder_id' => 'El cliente seleccionado ya no está disponible.']);
                }
            }

            $sale = Sale::create([
                'folio' => $folios->nextForBranch((int) $branch->id),
                'date' => now(),
                'employee_id' => $user->employee_id,
                'customer_id' => $creditCustomerId,
                'branch_id' => $branch->id,
                'cash_box_number' => (string) ($data['cash_box_number'] ?? '1'),
                'payment_method_id' => $paymentMethod->id,
                'total' => 0,
                'cash_received' => 0,
                'change_due' => 0,
                'status' => 'completed',
            ]);

            $total = 0;

            foreach ($data['items'] as $item) {
                $branchProduct = BranchProduct::with([
                    'product',
                    'product.barcodes:id,product_id,code',
                ])
                    ->whereKey($item['branch_product_id'])
                    ->lockForUpdate()
                    ->firstOrFail();

                if ((int) $branchProduct->branch_id !== (int) $branch->id) {
                    throw ValidationException::withMessages([
                        'items' => 'Uno de los productos no pertenece a la sucursal seleccionada.',
                    ]);
                }

                $quantity = (float) $item['quantity'];
                $product = $branchProduct->product;
                if ($product?->inventory_quantity_mode === 'legacy_presentation') {
                    throw ValidationException::withMessages([
                        'items' => 'El producto '.$product->name.' conserva existencias históricas por conciliar antes de venderse.',
                    ]);
                }

                $presentation = $item['presentation'] ?? 'piece';
                $isKilogram = ($product?->inventory_unit ?? $product?->unit) === 'kg';
                $piecesPerBox = (int) ($product?->pieces_per_box ?? 0);
                $piecesPerPackage = (int) ($product?->pieces_per_package ?? 0);
                if ($presentation === 'box' && (! $product?->has_box_presentation || $piecesPerBox < 2)) {
                    throw ValidationException::withMessages([
                        'items' => 'El producto '.($product?->name ?? 'seleccionado').' no tiene una presentación por caja configurada.',
                    ]);
                }
                if ($presentation === 'package' && (! $product?->has_package_presentation || $piecesPerPackage < 2)) {
                    throw ValidationException::withMessages(['items' => 'El producto '.($product?->name ?? 'seleccionado').' no tiene una presentación por paquete configurada.']);
                }

                if (($presentation === 'box' || ! $isKilogram) && abs($quantity - round($quantity)) > 0.0000001) {
                    throw ValidationException::withMessages([
                        'items' => 'Las piezas y cajas deben venderse en cantidades enteras.',
                    ]);
                }

                if ($isKilogram && $quantity > 999.999) {
                    throw ValidationException::withMessages([
                        'items' => 'Los kilogramos permiten hasta 999.999 por renglón.',
                    ]);
                }

                $baseQuantity = $presentation === 'box'
                    ? $quantity * $piecesPerBox
                    : ($presentation === 'package' ? $quantity * $piecesPerPackage : $quantity);
                $originalUnitPrice = $presentation === 'box'
                    ? (float) ($product?->sale_price_per_box ?? 0)
                    : ($presentation === 'package' ? (float) ($product?->sale_price_per_package ?? 0) : (float) ($product?->sale_price_per_piece ?? $product?->sale_price ?? 0));
                $discountPercentage = round((float) ($item['discount_percentage'] ?? 0), 2);
                $unitPrice = round($originalUnitPrice * (1 - ($discountPercentage / 100)), 2);
                $discountAmount = round(($originalUnitPrice - $unitPrice) * $quantity, 2);

                if ($discountPercentage < 0 || $discountPercentage > 100) {
                    throw ValidationException::withMessages([
                        'items' => 'El descuento debe estar entre 0% y 100%.',
                    ]);
                }

                if ($unitPrice > $originalUnitPrice) {
                    throw ValidationException::withMessages([
                        'items' => 'El precio final no puede ser mayor al precio original del producto.',
                    ]);
                }

                $calculatedSubtotal = round($quantity * $unitPrice, 2);
                $usesWeightRounding = $presentation === 'piece' && $isKilogram;
                $subtotal = $usesWeightRounding
                    ? HalfPesoRounding::apply($calculatedSubtotal)
                    : $calculatedSubtotal;
                $roundingAdjustment = round($subtotal - $calculatedSubtotal, 2);
                $total += $subtotal;

                $saleDetail = SaleDetail::create([
                    'sale_id' => $sale->id,
                    'product_id' => $branchProduct->product_id,
                    'barcode_id' => $item['barcode_id'] ?? null,
                    'lot_id' => null,
                    'quantity' => $quantity,
                    'sale_unit' => $presentation,
                    'base_quantity' => $baseQuantity,
                    'pieces_per_box' => $presentation === 'box' ? $piecesPerBox : ($presentation === 'package' ? $piecesPerPackage : null),
                    'original_unit_price' => $originalUnitPrice,
                    'discount_percentage' => $discountPercentage,
                    'discount_amount' => $discountAmount,
                    'unit_price' => $unitPrice,
                    'unit_cost' => $presentation === 'box'
                        ? ($product?->cost_per_box ?? 0)
                        : ($presentation === 'package' ? ($product?->cost_per_package ?? 0) : ($product?->cost_per_piece ?? $product?->cost ?? 0)),
                    'subtotal' => $subtotal,
                    'calculated_subtotal' => $calculatedSubtotal,
                    'rounding_adjustment' => $roundingAdjustment,
                ]);

                $stockService->move(
                    branchProduct: $branchProduct,
                    type: StockMovement::TYPE_OUT,
                    reason: StockMovement::REASON_SALE,
                    quantity: $baseQuantity,
                    notes: 'Venta generada desde punto de venta',
                    userId: $user->id,
                    saleId: $sale->id,
                    saleDetailId: $saleDetail->id,
                );

                $dailySummary->recordSale($sale, $saleDetail);
            }

            $total = round($total, 2);
            $isCashPayment = ! $isAccountCredit && $this->isCashPaymentMethod($paymentMethod->name);
            $cashReceived = $isCashPayment
                ? round((float) $data['cash_received'], 2)
                : ($isAccountCredit ? 0 : $total);

            if ($isCashPayment && $cashReceived < $total) {
                throw ValidationException::withMessages([
                    'cash_received' => 'El efectivo recibido no puede ser menor al total de la venta.',
                ]);
            }

            $sale->update([
                'total' => $total,
                'cash_received' => $cashReceived,
                'change_due' => $isCashPayment ? round($cashReceived - $total, 2) : 0,
            ]);

            if ($isAccountCredit) {
                $account = EmployeeCreditAccount::query()->firstOrCreate(
                    $creditCustomerId
                        ? ['customer_id' => $creditCustomerId]
                        : ['employee_id' => $creditEmployeeId],
                    ['active' => true]
                );
                $accountId = $account->id;
                if (! $account->active) {
                    throw ValidationException::withMessages(['credit_holder_id' => 'El crédito de esta persona no está habilitado.']);
                }
                $currentBalance = (float) $account->charges()->where('status', 'open')->sum('outstanding_amount');
                if ($account->credit_limit !== null && $currentBalance + $total > (float) $account->credit_limit) {
                    throw ValidationException::withMessages(['credit_holder_id' => 'La compra excede el límite de crédito disponible.']);
                }
                EmployeeCreditCharge::create([
                    'employee_credit_account_id' => $account->id,
                    'sale_id' => $sale->id,
                    'branch_id' => $branch->id,
                    'amount' => $total,
                    'outstanding_amount' => $total,
                    'estimated_payment_date' => $data['estimated_payment_date'] ?? null,
                    'status' => 'open',
                ]);
            }

            return $sale;
        }, 3);

        if ($accountId) {
            DB::afterCommit(fn () => broadcast(new CreditAccountChanged('charge_created', $accountId))->toOthers());
        }

        $expirationAlerts = $this->buildRemainingNearExpirationAlertsAfterSale($sale);

        $responsePayload = [
            'success' => 'Venta registrada correctamente.',
            'sale_folio' => $sale->folio,
            'print_job' => $this->buildPrintJobPayload($sale),
            'expiration_alerts' => $expirationAlerts,
        ];

        if ($request->expectsJson()) {
            return response()->json($responsePayload);
        }

        return back()->with($responsePayload);
    }

    public function cancel(Request $request, Sale $sale, SaleCancellationService $cancellationService)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.sale_detail_id' => ['required', 'integer', 'exists:sale_details,id'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0'],
        ]);

        $user = $request->user()->loadMissing(['branches', 'role']);
        $this->resolveBranchById($sale->branch_id, $user);

        $cancellation = $cancellationService->cancel(
            sale: $sale,
            user: $user,
            reason: $data['reason'],
            items: $data['items'],
        );

        $creditAccountId = EmployeeCreditCharge::query()
            ->where('sale_id', $sale->id)
            ->value('employee_credit_account_id');
        if ($creditAccountId) {
            DB::afterCommit(fn () => broadcast(new CreditAccountChanged('charge_adjusted', (int) $creditAccountId))->toOthers());
        }

        $responsePayload = [
            'success' => 'Devolucion del ticket '.$sale->folio.' registrada correctamente.',
            'sale_cancellation' => [
                'id' => $cancellation->id,
                'sale_id' => $sale->id,
                'folio' => $this->returnFolio($cancellation),
                'amount' => (float) $cancellation->amount,
                'cancelled_at' => LocalDateTime::human($cancellation->cancelled_at),
                'print_job' => $this->buildReturnPrintJobPayload($cancellation),
            ],
        ];

        if ($request->expectsJson()) {
            return response()->json($responsePayload);
        }

        return back()->with($responsePayload);
    }

    public function ticket(Request $request, Sale $sale)
    {
        $user = $request->user()->loadMissing(['branches', 'role']);
        $this->resolveBranchById($sale->branch_id, $user);

        return response()->json([
            'print_job' => $this->buildPrintJobPayload($sale),
        ]);
    }

    public function returnTicket(Request $request, Sale $sale, SaleCancellation $cancellation)
    {
        abort_unless((int) $cancellation->sale_id === (int) $sale->id, 404);

        $user = $request->user()->loadMissing(['branches', 'role']);
        $this->resolveBranchById($sale->branch_id, $user);

        return response()->json([
            'print_job' => $this->buildReturnPrintJobPayload($cancellation),
        ]);
    }

    public function voidReturn(Request $request, Sale $sale, SaleCancellation $cancellation, SaleCancellationService $cancellationService)
    {
        abort_unless((int) $cancellation->sale_id === (int) $sale->id, 404);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $user = $request->user()->loadMissing(['branches', 'role']);
        $this->resolveBranchById($sale->branch_id, $user);

        $cancellationService->voidCancellation(
            sale: $sale,
            cancellation: $cancellation,
            user: $user,
            reason: $data['reason'],
        );

        $creditAccountId = EmployeeCreditCharge::query()
            ->where('sale_id', $sale->id)
            ->value('employee_credit_account_id');
        if ($creditAccountId) {
            DB::afterCommit(fn () => broadcast(new CreditAccountChanged('return_voided', (int) $creditAccountId))->toOthers());
        }

        return back()->with('success', 'La devolución '.$this->returnFolio($cancellation).' fue anulada correctamente.');
    }

    private function nearExpirationProducts(Branch $branch, int $limit): Collection
    {
        return BranchProduct::query()
            ->with([
                'product:id,name,unit,inventory_unit,pieces_per_box,pieces_per_package,has_box_presentation,has_package_presentation',
                'batches' => fn ($query) => $this->applyNearExpirationBatchConstraints($query),
            ])
            ->withMin([
                'batches as near_expiration_date' => fn ($query) => $this->applyNearExpirationBatchConstraints($query),
            ], 'expiration_date')
            ->where('branch_id', $branch->id)
            ->where('status', BranchProduct::STATUS_ACTIVE)
            ->whereHas('product', fn ($query) => $query->where('active', true))
            ->whereHas('batches', fn ($query) => $this->applyNearExpirationBatchConstraints($query))
            ->orderBy('near_expiration_date')
            ->limit($limit)
            ->get();
    }

    private function applyNearExpirationBatchConstraints($query)
    {
        $localToday = LocalDateTime::today();

        return $query
            ->whereIn('status', [
                ProductBatch::STATUS_ACTIVE,
                ProductBatch::STATUS_SEASONAL,
            ])
            ->where('quantity', '>', 0)
            ->whereNotNull('expiration_date')
            ->whereDate('expiration_date', '>=', $localToday)
            ->whereDate('expiration_date', '<=', Carbon::parse($localToday)->addDays(20)->toDateString())
            ->orderBy('expiration_date')
            ->orderBy('received_at')
            ->orderBy('id');
    }

    private function mapBranchProduct(BranchProduct $branchProduct, bool $includeNearExpirationAlert = true): array
    {
        $product = $branchProduct->product;
        $primaryBarcode = $product?->barcodes?->first();

        return [
            'branch_product_id' => $branchProduct->id,
            'product_id' => $branchProduct->product_id,
            'barcode_id' => $primaryBarcode?->id,
            'barcode' => $branchProduct->barcode ?? $primaryBarcode?->code ?? '',
            'barcodes' => $product?->barcodes?->pluck('code')->values() ?? [],
            'name' => $product?->name ?? 'Producto sin nombre',
            'category' => $product?->category?->name ?? '',
            'image' => $product?->image
                ? route('inventory.products.image', ['product' => $product->id])
                : null,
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
                ->all(),
            'price' => (float) ($product?->sale_price_per_piece ?? $product?->sale_price ?? 0),
            'sale_price_per_piece' => (float) ($product?->sale_price_per_piece ?? $product?->sale_price ?? 0),
            'sale_price_per_box' => (float) ($product?->sale_price_per_box ?? 0),
            'sale_price_per_package' => (float) ($product?->sale_price_per_package ?? 0),
            'has_box_presentation' => (bool) $product?->has_box_presentation,
            'has_package_presentation' => (bool) $product?->has_package_presentation,
            'pieces_per_box' => (int) ($product?->pieces_per_box ?? 0),
            'pieces_per_package' => (int) ($product?->pieces_per_package ?? 0),
            'inventory_unit' => $product?->inventory_unit ?? $product?->unit ?? 'pza',
            'inventory_quantity_mode' => $product?->inventory_quantity_mode ?? 'base',
            'cost' => (float) ($product?->cost ?? 0),
            'margin_percentage' => (float) ($product?->margin_percentage ?? 0),
            'stock' => (float) ($branchProduct->stock ?? 0),
            'tracks_batches' => (bool) $branchProduct->tracks_batches,
            // La alerta de caducidad se calcula fuera del buscador para mantenerlo inmediato.
            'near_expiration_alert' => $includeNearExpirationAlert
                ? $this->mapNearExpirationBatch($branchProduct)
                : null,
            'searchable' => mb_strtolower(implode(' ', array_filter([
                $product?->name,
                $branchProduct->barcode,
                $primaryBarcode?->code,
                $product?->category?->name,
            ]))),
        ];
    }

    private function allowedBranches($user)
    {
        return $user->accessibleBranchesQuery()
            ->select('branches.id', 'branches.name', 'branches.slug', 'branches.color')
            ->orderBy('name')
            ->get();
    }

    private function mapRecentSale(Sale $sale): array
    {
        $activeReturns = $sale->cancellations->whereNull('voided_at');
        $returnedAmount = (float) $activeReturns->sum('amount');
        $hasReturns = $activeReturns->isNotEmpty();

        return [
            'id' => (int) $sale->id,
            'operation_type' => 'sale',
            'folio' => $sale->folio ?: 'V-'.str_pad((string) $sale->id, 6, '0', STR_PAD_LEFT),
            'date' => LocalDateTime::iso($sale->date),
            'date_display' => LocalDateTime::human($sale->date) ?? '-',
            'date_sort' => LocalDateTime::format($sale->date, 'Y-m-d H:i:s') ?? '',
            'branch' => $sale->branch?->name ?? '-',
            'holder' => $this->creditHolderName($sale->creditCharge?->account) ?: ($sale->customer?->name ?? 'Público en General'),
            'seller' => trim(($sale->employee?->first_name ?? '').' '.($sale->employee?->last_name ?? '')) ?: 'Sin vendedor',
            'payment_method' => $sale->paymentMethod
                ? $this->displayPaymentMethodName($sale->paymentMethod->name)
                : 'Sin metodo',
            'cash_box_number' => $sale->cash_box_number ?: '1',
            'status' => $sale->status,
            'status_label' => $sale->status === 'cancelled'
                ? 'Devolución total'
                : ($hasReturns ? 'Devolución parcial' : 'Completada'),
            'visual_status' => $sale->status === 'cancelled' ? 'returned' : ($hasReturns ? 'partial_return' : 'completed'),
            'can_cancel' => $sale->status === 'completed' && $sale->details->contains(
                fn (SaleDetail $detail) => (float) $detail->quantity - (float) $detail->activeCancellationDetails->sum('quantity') > 0.000001
            ),
            'total' => (float) $sale->total,
            'returned_amount' => $returnedAmount,
            'effective_total' => max(0, (float) $sale->total - $returnedAmount),
            'details' => $sale->details
                ->map(fn (SaleDetail $detail) => $this->mapRecentSaleDetail($detail))
                ->values()
                ->all(),
            'returns' => $sale->cancellations
                ->map(fn ($cancellation) => [
                    'id' => (int) $cancellation->id,
                    'folio' => $this->returnFolio($cancellation),
                    'reason' => $cancellation->reason,
                    'amount' => (float) $cancellation->amount,
                    'cancelled_at_display' => LocalDateTime::human($cancellation->cancelled_at) ?? '-',
                    'cancelled_by' => $cancellation->cancelledBy?->name ?? 'Sin usuario',
                    'is_voided' => $cancellation->isVoided(),
                    'voided_at_display' => LocalDateTime::human($cancellation->voided_at),
                    'voided_by' => $cancellation->voidedBy?->name,
                    'void_reason' => $cancellation->void_reason,
                    'can_void' => ! $cancellation->isVoided(),
                    'application_label' => $this->returnApplicationLabel($cancellation, $sale),
                    'account_balance_before' => $cancellation->account_balance_before !== null
                        ? (float) $cancellation->account_balance_before
                        : null,
                    'account_balance_after' => $cancellation->account_balance_after !== null
                        ? (float) $cancellation->account_balance_after
                        : null,
                    'items' => $cancellation->details->map(fn ($detail) => [
                        'product' => $detail->product?->name ?? 'Producto sin nombre',
                        'code' => $detail->barcode?->code ?? '-',
                        'quantity' => (float) $detail->quantity,
                        'quantity_display' => $this->formatReturnQuantity($detail),
                        'unit_price' => (float) $detail->unit_price,
                        'subtotal' => (float) $detail->subtotal,
                    ])->values()->all(),
                ])
                ->values()
                ->all(),
        ];
    }

    private function mapRecentPayment(EmployeeCreditPayment $payment): array
    {
        $folioCounts = $payment->allocations
            ->map(fn ($allocation) => $allocation->charge?->sale)
            ->filter()
            ->unique('id')
            ->countBy('folio');

        return [
            'id' => 'payment-'.$payment->id,
            'operation_type' => 'payment',
            'folio' => $payment->folio ?: 'ABO-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT),
            'date_display' => LocalDateTime::human($payment->paid_at) ?? '-',
            'date_sort' => LocalDateTime::format($payment->paid_at, 'Y-m-d H:i:s') ?? '',
            'branch' => $payment->branch?->name ?? '-',
            'holder' => $this->creditHolderName($payment->account) ?: 'Titular sin nombre',
            'seller' => $payment->receivedBy?->name ?? 'Sin usuario',
            'payment_method' => $payment->paymentMethod?->name ?? 'Sin método',
            'cash_box_number' => $payment->cash_box_number ?: '1',
            'status' => 'payment',
            'status_label' => 'Abono aplicado',
            'visual_status' => 'payment',
            'can_cancel' => false,
            'total' => (float) $payment->amount,
            'cash_received' => (float) ($payment->cash_received ?? $payment->amount),
            'change_due' => (float) ($payment->change_due ?? 0),
            'applied_sales' => $payment->allocations->map(fn ($allocation) => [
                'id' => (int) $allocation->id,
                'folio' => ($allocation->charge?->sale?->folio ?? 'Sin ticket vinculado')
                    .($folioCounts->get($allocation->charge?->sale?->folio) > 1
                        ? ' · '.($allocation->charge?->sale?->branch?->name ?: 'Sucursal #'.$allocation->charge?->sale?->branch_id)
                        : ''),
                'amount' => (float) $allocation->amount,
            ])->values()->all(),
            'details' => [],
            'returns' => [],
        ];
    }

    private function creditHolderName($account): string
    {
        if (! $account) return '';
        if ($account->customer) return $account->customer->name ?: trim(($account->customer->first_name ?? '').' '.($account->customer->last_name ?? ''));

        return trim(($account->employee?->first_name ?? '').' '.($account->employee?->last_name ?? ''));
    }

    private function applyHistoryPaymentMethodFilter($query, string $paymentMethod): void
    {
        if (! in_array($paymentMethod, ['cash', 'card', 'credit'], true)) return;

        $query->whereHas('paymentMethod', function ($paymentQuery) use ($paymentMethod) {
            $paymentQuery->where(function ($nameQuery) use ($paymentMethod) {
                match ($paymentMethod) {
                    'cash' => $nameQuery->where('name', 'like', '%Efectivo%'),
                    'card' => $nameQuery
                        ->where('name', 'like', '%Tarjeta%')
                        ->orWhere('name', 'like', '%Débito%')
                        ->orWhere('name', 'like', '%Debito%'),
                    default => $nameQuery
                        ->where('name', 'like', '%Crédito empleado%')
                        ->orWhere('name', 'like', '%Credito empleado%'),
                };
            });
        });
    }

    private function mapRecentSaleDetail(SaleDetail $detail): array
    {
        $product = $detail->product;
        $unit = strtolower($product?->inventory_unit ?? $product?->unit ?? 'pza') === 'kg' ? 'kg' : 'pza';
        $baseQuantity = (float) ($detail->base_quantity ?? $detail->quantity ?? 0);

        return [
            'id' => (int) $detail->id,
            'product' => $product?->name ?? 'Producto sin nombre',
            'code' => $product?->barcodes?->first()?->code ?? '-',
            'quantity_display' => $this->formatQuantityForTicket($baseQuantity, $unit),
            'quantity' => (float) $detail->quantity,
            'returned_quantity' => (float) $detail->activeCancellationDetails->sum('quantity'),
            'remaining_quantity' => max(0, (float) $detail->quantity - (float) $detail->activeCancellationDetails->sum('quantity')),
            'sale_unit' => $detail->sale_unit,
            'unit_price' => (float) $detail->unit_price,
            'discount_amount' => (float) ($detail->discount_amount ?? 0),
            'subtotal' => (float) $detail->subtotal,
        ];
    }

    private function formatQuantityForTicket(float $quantity, string $unit): string
    {
        if ($unit !== 'kg') {
            return ((string) (int) round($quantity)).' pzas';
        }

        $formatted = rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.') ?: '0';

        return \App\Support\QuantityFormatter::withUnit($quantity, 'kg');
    }

    private function shouldShowBranchSelector(Request $request, $user, $allowedBranches): bool
    {
        return ! $request->filled('branch') && $allowedBranches->count() > 1;
    }

    private function resolveBranch(Request $request, $user, $allowedBranches): ?Branch
    {
        $branchId = $request->query('branch');

        if (! $branchId && $allowedBranches->count() === 1) {
            $branchId = $allowedBranches->first()->id;
        }

        if (! $branchId && $allowedBranches->isNotEmpty()) {
            $branchId = $allowedBranches->first()->id;
        }

        if (! $branchId) {
            return null;
        }

        return $this->resolveBranchById($branchId, $user);
    }

    private function resolveBranchById($branchId, $user): Branch
    {
        $query = Branch::query()->whereKey($branchId)->where('active', true);

        if (! $user->hasPermission(SystemPermission::BRANCHES_ACCESS_ALL)) {
            $query->whereIn('id', $user->accessibleBranchIds());
        }

        return $query->firstOrFail();
    }

    private function mapNearExpirationBatch(BranchProduct $branchProduct): ?array
    {
        $batch = $branchProduct->batches->first();

        if (! $batch) {
            return null;
        }

        return [
            'lot_number' => $batch->lot_number,
            'quantity' => (float) $batch->quantity,
            // El lote siempre guarda la existencia en la unidad base. Se envían
            // también sus presentaciones para que el POS la describa igual que
            // el resto del inventario: cajas/piezas o kg/gramos, según aplique.
            'inventory_unit' => $branchProduct->product?->inventory_unit
                ?? $branchProduct->product?->unit
                ?? 'pza',
            'has_box_presentation' => (bool) $branchProduct->product?->has_box_presentation,
            'has_package_presentation' => (bool) $branchProduct->product?->has_package_presentation,
            'pieces_per_box' => (int) ($branchProduct->product?->pieces_per_box ?? 0),
            'pieces_per_package' => (int) ($branchProduct->product?->pieces_per_package ?? 0),
            'expiration_date' => optional($batch->expiration_date)?->toDateString(),
            'formatted_expiration_date' => $batch->formatted_expiration_date,
            'days_to_expire' => $batch->days_to_expire,
            'message' => $batch->expiration_human_text,
        ];
    }

    private function allowedPaymentMethods(): Collection
    {
        return PaymentMethod::query()
            ->where('active', true)
            ->where(function ($query) {
                $query
                    ->whereRaw('LOWER(name) LIKE ?', ['%efectivo%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%cash%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%tarjeta%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%card%'])
                    ->orWhereRaw('LOWER(name) LIKE ?', ['%debito%']);
            })
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(function (PaymentMethod $method) {
                $method->name = $this->displayPaymentMethodName($method->name);

                return $method;
            });
    }

    private function defaultPaymentMethodId(?Collection $paymentMethods = null): ?int
    {
        return ($paymentMethods ?? $this->allowedPaymentMethods())->first()?->id;
    }

    private function isCashPaymentMethod(string $methodName): bool
    {
        $normalized = $this->normalizedPaymentMethodName($methodName);

        return str_contains($normalized, 'efectivo') || str_contains($normalized, 'cash');
    }

    private function displayPaymentMethodName(string $methodName): string
    {
        $normalized = $this->normalizedPaymentMethodName($methodName);

        if (str_contains($normalized, 'credito empleado')) {
            return 'Crédito empleado';
        }

        if (str_contains($normalized, 'tarjeta') || str_contains($normalized, 'card') || str_contains($normalized, 'credito') || str_contains($normalized, 'debito')) {
            return 'Tarjeta';
        }

        return 'Efectivo';
    }

    private function normalizedPaymentMethodName(string $methodName): string
    {
        $normalized = mb_strtolower($methodName);

        return strtr($normalized, [
            'á' => 'a',
            'é' => 'e',
            'í' => 'i',
            'ó' => 'o',
            'ú' => 'u',
            'Á' => 'a',
            'É' => 'e',
            'Í' => 'i',
            'Ó' => 'o',
            'Ú' => 'u',
        ]);
    }

    private function buildNearExpirationAlerts(Collection $branchProducts): Collection
    {
        return $branchProducts
            ->map(function (BranchProduct $branchProduct) {
                $alert = $this->mapNearExpirationBatch($branchProduct);

                if (! $alert) {
                    return null;
                }

                return [
                    'branch_product_id' => $branchProduct->id,
                    'product_name' => $branchProduct->product?->name ?? 'Producto sin nombre',
                    ...$alert,
                ];
            })
            ->filter()
            ->sortBy([
                ['days_to_expire', 'asc'],
                ['product_name', 'asc'],
            ])
            ->values();
    }

    private function buildRemainingNearExpirationAlertsAfterSale(Sale $sale): array
    {
        $localToday = LocalDateTime::today();

        $branchProducts = BranchProduct::query()
            ->with([
                'product:id,name,unit,inventory_unit,pieces_per_box,pieces_per_package,has_box_presentation,has_package_presentation',
                'batches' => fn ($query) => $query
                    ->whereIn('status', [
                        ProductBatch::STATUS_ACTIVE,
                        ProductBatch::STATUS_SEASONAL,
                    ])
                    ->where('quantity', '>', 0)
                    ->whereNotNull('expiration_date')
                    ->whereDate('expiration_date', '>=', $localToday)
                    ->whereDate('expiration_date', '<=', Carbon::parse($localToday)->addDays(20)->toDateString())
                    ->orderBy('expiration_date')
                    ->orderBy('received_at')
                    ->orderBy('id'),
            ])
            ->where('branch_id', $sale->branch_id)
            ->where('status', BranchProduct::STATUS_ACTIVE)
            ->whereHas('product', fn ($query) => $query->where('active', true))
            ->get();

        return $this->buildNearExpirationAlerts($branchProducts)
            ->take(12)
            ->values()
            ->all();
    }

    private function buildPrintJobPayload(Sale $sale): array
    {
        $sale->loadMissing([
            'branch:id,name',
            'employee:id,first_name,last_name',
            'paymentMethod:id,name',
            'details.product:id,name',
        ]);

        return [
            'sale_id' => $sale->id,
            'folio' => $sale->folio,
            'date' => LocalDateTime::human($sale->date),
            'branch_name' => $sale->branch?->name ?? 'Sucursal',
            'payment_method' => $sale->paymentMethod
                ? $this->displayPaymentMethodName($sale->paymentMethod->name)
                : 'Sin metodo',
            // El pulso del cajón se limita a ventas cobradas en efectivo.
            // Tarjeta y crédito deben imprimir su ticket sin abrirlo.
            'open_cash_drawer' => $sale->paymentMethod
                ? $this->isCashPaymentMethod($sale->paymentMethod->name)
                : false,
            'employee_name' => trim(
                ($sale->employee?->first_name ?? '').' '.($sale->employee?->last_name ?? '')
            ) ?: 'Sin empleado',
            'user_name' => auth()->user()?->name ?? null,
            'total' => (float) $sale->total,
            'cash_received' => (float) $sale->cash_received,
            'change_due' => (float) $sale->change_due,
            'items' => $sale->details->map(function (SaleDetail $detail) {
                return [
                    'product_name' => $detail->product?->name ?? 'Producto',
                    'quantity' => (float) $detail->quantity,
                    'sale_unit' => $detail->sale_unit ?? 'piece',
                    'pieces_per_box' => $detail->pieces_per_box,
                    'unit_price' => (float) $detail->unit_price,
                    'subtotal' => (float) $detail->subtotal,
                    'discount_percentage' => (float) ($detail->discount_percentage ?? 0),
                    'discount_amount' => (float) ($detail->discount_amount ?? 0),
                ];
            })->values()->all(),
        ];
    }

    private function buildReturnPrintJobPayload(SaleCancellation $cancellation): array
    {
        $cancellation->loadMissing([
            'sale.branch:id,name',
            'sale.paymentMethod:id,name',
            'sale.creditCharge:id,sale_id,employee_credit_account_id',
            'details.product:id,name,inventory_unit,unit',
            'cancelledBy:id,name',
        ]);
        $sale = $cancellation->sale;

        $template = TicketTemplate::documentTemplate('sale-return');

        return [
            'type' => 'sale_return',
            'document_title' => $cancellation->isVoided() ? 'COMPROBANTE DE DEVOLUCION ANULADA' : $template->settings['subheader_text'],
            'template_settings' => VisualPrintLayout::withActive('sale-return', $template->settings),
            'template_slug' => $template->slug,
            'sale_id' => (int) $sale->id,
            'sale_cancellation_id' => (int) $cancellation->id,
            'folio' => $this->returnFolio($cancellation),
            'original_sale_folio' => $sale->folio,
            'date' => LocalDateTime::human($cancellation->cancelled_at),
            'branch_name' => $sale->branch?->name ?? 'Sucursal',
            'payment_method' => $this->returnApplicationLabel($cancellation, $sale),
            'user_name' => $cancellation->cancelledBy?->name ?? 'Sin usuario',
            'cash_box_number' => (string) ($cancellation->cash_box_number ?: '1'),
            'total' => (float) $cancellation->amount,
            'cash_received' => 0,
            'change_due' => 0,
            'account_balance_before' => $cancellation->account_balance_before !== null
                ? (float) $cancellation->account_balance_before
                : null,
            'account_balance_after' => $cancellation->account_balance_after !== null
                ? (float) $cancellation->account_balance_after
                : null,
            'reason' => $cancellation->reason,
            'is_voided' => $cancellation->isVoided(),
            'void_reason' => $cancellation->void_reason,
            'items' => $cancellation->details->map(fn ($detail) => [
                'product_name' => $detail->product?->name ?? 'Producto',
                'quantity' => (float) $detail->quantity,
                'sale_unit' => $detail->sale_unit ?? 'piece',
                'pieces_per_box' => $detail->pieces_per_box,
                'unit_price' => (float) $detail->unit_price,
                'subtotal' => (float) $detail->subtotal,
                'discount_percentage' => 0,
                'discount_amount' => 0,
            ])->values()->all(),
        ];
    }

    private function returnFolio(SaleCancellation $cancellation): string
    {
        return 'DEV-'.str_pad((string) $cancellation->id, 6, '0', STR_PAD_LEFT);
    }

    private function returnApplicationLabel(SaleCancellation $cancellation, Sale $sale): string
    {
        $type = $cancellation->application_type;

        if ($type === 'account_adjustment' || (! $type && $sale->creditCharge)) {
            return 'Descuento a estado de cuenta';
        }

        if ($type === 'cash_refund') {
            return 'Efectivo devuelto';
        }

        $method = $sale->paymentMethod
            ? $this->displayPaymentMethodName($sale->paymentMethod->name)
            : 'metodo original';

        return 'Reembolso por '.$method;
    }

    private function formatReturnQuantity($detail): string
    {
        $unit = $detail->sale_unit === 'box'
            ? 'cajas'
            : (strtolower((string) ($detail->product?->inventory_unit ?? $detail->product?->unit)) === 'kg' ? 'kg' : 'pzas');
        $quantity = rtrim(rtrim(number_format((float) $detail->quantity, 3, '.', ''), '0'), '.') ?: '0';

        return \App\Support\QuantityFormatter::withUnit($detail->quantity, $unit);
    }
}
