<?php

namespace App\Http\Controllers\Purchasing;

use App\Enums\AccountCategoryEnum;
use App\Enums\BilledBy;
use App\Enums\PaymentTerm;
use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\PurchaseOrderFormRequest;
use App\Services\Master\AccountService;
use App\Services\Master\ContactService;
use App\Services\Master\ProductService;
use App\Services\ProjectedCostService;
use App\Services\Purchasing\PurchaseOrderService;
use App\Services\Master\WarehouseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class PurchaseOrderController extends Controller
{
    private PurchaseOrderService $purchaseOrderService;
    private ProductService $productService;
    private WarehouseService $warehouseService;
    private ContactService $contactService;
    private AccountService $accountService;

    public function __construct(PurchaseOrderService $purchaseOrderService, ProductService $productService, WarehouseService $warehouseService, ContactService $contactService, AccountService $accountService)
    {
        $this->purchaseOrderService = $purchaseOrderService;
        $this->productService = $productService;
        $this->warehouseService = $warehouseService;
        $this->contactService = $contactService;
        $this->accountService = $accountService;
    }

    public function index()
    {
        $data = [
            'currentPage'    => 'pembelian',
            'breadcrumb'     => [['label' => 'Pemesanan Pembelian']],
            'status' => PurchaseOrderStatus::dropdownOptions(),
        ];
        return view('purchasing.purchase-order.index', $data);
    }

    public function datatable(Request $request)
    {
        $data = $this->purchaseOrderService->fetchPurchaseOrderTableData($request);

        // Only the PO list asks for the SO link cards; other pickers reuse this endpoint
        if ($request->boolean('with_link_stats')) {
            return response()->json([
                ...$data->toArray(),
                'link_stats' => $this->purchaseOrderService->fetchSalesOrderLinkStats($request),
            ]);
        }

        return response()->json($data);
    }

    // Stock and other open POs for the PO form's projected HPP, keyed by product ID
    public function projectedCosts(Request $request, ProjectedCostService $projectedCostService)
    {
        $validated = $request->validate([
            'warehouse_id' => 'required|integer',
            'product_ids' => 'required|array|max:200',
            'product_ids.*' => 'integer',
            'exclude_id' => 'nullable|integer',
        ]);

        $rows = $projectedCostService->fetchProjectionByWarehouse(
            companyID: config('context.selected_company_id'),
            productIDs: array_map('intval', $validated['product_ids']),
            warehouseID: (int) $validated['warehouse_id'],
            excludePurchaseOrderID: isset($validated['exclude_id']) ? (int) $validated['exclude_id'] : null,
        );

        return response()->json($rows->keyBy('product_id'));
    }

    public function create()
    {
        $companyID = config('context.selected_company_id');
        $data = [
            'currentPage' => 'pembelian',
            'breadcrumb'  => [
                ['label' => 'Pemesanan Pembelian', 'url' => route('purchasings.purchase_orders.index')],
                ['label' => 'Tambah'],
            ],
            'number' => $this->purchaseOrderService->generatePONumber(),
            'paymentTerms' => PaymentTerm::dropdownOptions(),
            'products' => $this->productService->fetchProductData(companyID: $companyID),
            'warehouses' => $this->warehouseService->fetchWarehouseData(),
            'suppliers' => $this->contactService->fetchContactData('supplier'),
            'cashBankAccounts' => $this->accountService->fetchAccountData(companyID: $companyID, categoryID: AccountCategoryEnum::CASH_BANK->value),
            'accounts' => $this->accountService->fetchAccountData(companyID: $companyID),
            'billedByOptions' => BilledBy::purchasesDropdownOptions(),
        ];
        return view('purchasing.purchase-order.create', $data);
    }

    public function store(PurchaseOrderFormRequest $request)
    {
        try {
            $this->purchaseOrderService->storePurchaseOrder($request);
            return response()->json(['redirect' => route('purchasings.purchase_orders.index'), 'message' => 'Purchase Order berhasil dibuat.']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error PurchaseOrderController@store: ' . $e->getMessage(), [
                'exception' => $e,
                'request' => $this->loggableRequest($request),
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba membuat Purchase Order. Silakan coba lagi.'], 500);
        }
    }

    public function show(int $id)
    {
        $purchaseOrder = $this->purchaseOrderService->fetchPurchaseOrderByID($id);
        if (!$purchaseOrder) {
            abort(404, 'Purchase Order tidak ditemukan.');
        }

        $data = [
            'currentPage' => 'pembelian',
            'breadcrumb'  => [
                ['label' => 'Pemesanan Pembelian', 'url' => route('purchasings.purchase_orders.index')],
                ['label' => 'Detail'],
            ],
            'purchaseOrder' => $purchaseOrder,
        ];
        return view('purchasing.purchase-order.show', $data);
    }

    public function print(int $id)
    {
        $purchaseOrder = $this->purchaseOrderService->fetchPurchaseOrderByID($id);
        if (!$purchaseOrder) {
            abort(404, 'Purchase Order tidak ditemukan.');
        }
        // The detail query only selects the supplier's name; the printed document also shows the address
        $purchaseOrder->load('supplier');

        return view('print.purchase-order', ['purchaseOrder' => $purchaseOrder]);
    }

    public function edit(int $id)
    {
        $purchaseOrder = $this->purchaseOrderService->fetchPurchaseOrderByID($id);
        if (!$purchaseOrder) {
            abort(404, 'Purchase Order tidak ditemukan.');
        }
        abort_unless_draft($purchaseOrder->status, 'Purchase Order');

        $companyID = config('context.selected_company_id');

        $data = [
            'currentPage' => 'pembelian',
            'breadcrumb'  => [
                ['label' => 'Pemesanan Pembelian', 'url' => route('purchasings.purchase_orders.index')],
                ['label' => 'Edit'],
            ],
            'purchaseOrder' => $purchaseOrder,
            'paymentTerms' => PaymentTerm::dropdownOptions(),
            'products' => $this->productService->fetchProductData($companyID),
            'warehouses' => $this->warehouseService->fetchWarehouseData(),
            'suppliers' => $this->contactService->fetchContactData('supplier'),
            'cashBankAccounts' => $this->accountService->fetchAccountData(companyID: $companyID, categoryID: AccountCategoryEnum::CASH_BANK->value),
            'accounts' => $this->accountService->fetchAccountData(companyID: $companyID),
            'billedByOptions' => BilledBy::purchasesDropdownOptions(),
        ];
        return view('purchasing.purchase-order.edit', $data);
    }

    public function update(PurchaseOrderFormRequest $request, int $id)
    {
        try {
            $this->purchaseOrderService->updatePurchaseOrder($request, $id);
            return response()->json(['redirect' => route('purchasings.purchase_orders.index'), 'message' => 'Pemesanan pembelian berhasil diperbarui.']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error PurchaseOrderController@update: ' . $e->getMessage(), [
                'exception' => $e,
                'request' => $this->loggableRequest($request),
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba memperbarui Pemesanan pembelian. Silakan coba lagi.'], 500);
        }
    }

    public function open(int $id)
    {
        try {
            $this->purchaseOrderService->changePurchaseOrderStatus($id, PurchaseOrderStatus::OPEN->value);
            return response()->json(['message' => 'Status Pemesanan pembelian berhasil diubah menjadi "Open"']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error PurchaseOrderController@open: ' . $e->getMessage(), [
                'exception' => $e,
                'purchase_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba membuka Pemesanan pembelian. Silakan coba lagi.'], 500);
        }
    }

    public function close(int $id)
    {
        try {
            $this->purchaseOrderService->changePurchaseOrderStatus($id, PurchaseOrderStatus::CLOSED->value);
            return response()->json(['message' => 'Status Pemesanan pembelian berhasil diubah menjadi "Closed"']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error PurchaseOrderController@close: ' . $e->getMessage(), [
                'exception' => $e,
                'purchase_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba menutup Pemesanan pembelian. Silakan coba lagi.'], 500);
        }
    }

    public function revertToDraft(int $id)
    {
        try {
            $this->purchaseOrderService->revertPurchaseOrderToDraft($id);
            return response()->json(['message' => 'Pemesanan pembelian berhasil dikembalikan ke draft.']);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error PurchaseOrderController@revertToDraft: ' . $e->getMessage(), [
                'exception' => $e,
                'purchase_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba mengembalikan Pemesanan pembelian ke draft. Silakan coba lagi.'], 500);
        }
    }

    public function cancel(int $id)
    {
        try {
            $this->purchaseOrderService->changePurchaseOrderStatus($id, PurchaseOrderStatus::CANCELLED->value);
            return response()->json(['message' => 'Status Pemesanan pembelian berhasil diubah menjadi "Cancelled"']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error PurchaseOrderController@cancel: ' . $e->getMessage(), [
                'exception' => $e,
                'purchase_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba membatalkan Pemesanan pembelian. Silakan coba lagi.'], 500);
        }
    }
}
