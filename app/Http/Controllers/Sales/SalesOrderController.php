<?php

namespace App\Http\Controllers\Sales;

use App\Enums\AccountCategoryEnum;
use App\Enums\PaymentTerm;
use App\Enums\SalesOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\SalesOrderFormRequest;
use App\Services\Master\AccountService;
use App\Services\Master\ContactService;
use App\Services\Master\ProductService;
use App\Services\Sales\SalesOrderService;
use App\Services\Master\WarehouseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class SalesOrderController extends Controller
{
    private SalesOrderService $salesOrderService;
    private WarehouseService $warehouseService;
    private ContactService $contactService;
    private AccountService $accountService;
    protected ProductService $productService;

    public function __construct(SalesOrderService $salesOrderService, WarehouseService $warehouseService, ContactService $contactService, AccountService $accountService, ProductService $productService)
    {
        $this->salesOrderService = $salesOrderService;
        $this->warehouseService = $warehouseService;
        $this->contactService = $contactService;
        $this->accountService = $accountService;
        $this->productService = $productService;
    }

    public function index()
    {
        $data = [
            'currentPage'    => 'penjualan',
            'breadcrumb'     => [['label' => 'Pemesanan Penjualan']],
            'status' => SalesOrderStatus::dropdownOptions(),
        ];
        return view('sales.sales-order.index', $data);
    }

    public function datatable(Request $request)
    {
        $data = $this->salesOrderService->fetchSalesOrderTableData($request);
        return response()->json($data);
    }

    public function create()
    {
        $companyID = config('context.selected_company_id');
        $data = [
            'currentPage' => 'penjualan',
            'breadcrumb'  => [
                ['label' => 'Pemesanan Penjualan', 'url' => route('sales.sales_orders.index')],
                ['label' => 'Tambah'],
            ],
            'number' => $this->salesOrderService->generateSONumber(),
            'paymentTerms' => PaymentTerm::dropdownOptions(),
            'products' => $this->productService->fetchProductDataWithUnitCost($companyID),
            'warehouses' => $this->warehouseService->fetchWarehouseData(),
            'customers' => $this->contactService->fetchContactData('customer'),
            'salesPersons' => $this->contactService->fetchContactData('employee'),
            'cashBankAccounts' => $this->accountService->fetchAccountData(companyID: $companyID, categoryID: AccountCategoryEnum::CASH_BANK->value),
            'accounts' => $this->accountService->fetchAccountData(companyID: $companyID),
            'purchaseOrders' => $this->salesOrderService->fetchLinkablePurchaseOrders($companyID),
        ];
        return view('sales.sales-order.create', $data);
    }

    public function store(SalesOrderFormRequest $request)
    {
        try {
            $this->salesOrderService->storeSalesOrder($request);
            return response()->json(['redirect' => route('sales.sales_orders.index'), 'message' => 'Pemesanan penjualan berhasil dibuat.']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error SalesOrderController@store: ' . $e->getMessage(), [
                'exception' => $e,
                'request' => $this->loggableRequest($request),
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba membuat Pemesanan penjualan. Silakan coba lagi.'], 500);
        }
    }

    public function show(int $id)
    {
        $salesOrder = $this->salesOrderService->fetchSalesOrderByID($id);
        if (!$salesOrder) {
            abort(404, 'Pemesanan penjualan tidak ditemukan.');
        }

        $data = [
            'currentPage' => 'penjualan',
            'breadcrumb'  => [
                ['label' => 'Pemesanan Penjualan', 'url' => route('sales.sales_orders.index')],
                ['label' => 'Detail'],
            ],
            'salesOrder' => $salesOrder,
            'purchaseOrders' => $this->salesOrderService->fetchLinkablePurchaseOrders($salesOrder->company_id, $salesOrder->id),
        ];
        return view('sales.sales-order.show', $data);
    }

    public function print(int $id)
    {
        $salesOrder = $this->salesOrderService->fetchSalesOrderByID($id);
        if (!$salesOrder) {
            abort(404, 'Pemesanan penjualan tidak ditemukan.');
        }
        // The detail query only selects the customer's name; the printed document also shows the address
        $salesOrder->load('customer');

        return view('print.sales-order', ['salesOrder' => $salesOrder]);
    }

    public function edit(int $id)
    {
        $salesOrder = $this->salesOrderService->fetchSalesOrderByID($id);
        if (!$salesOrder) {
            abort(404, 'Pemesanan penjualan tidak ditemukan.');
        }
        abort_unless_draft($salesOrder->status, 'Pemesanan penjualan');

        $companyID = config('context.selected_company_id');

        $data = [
            'currentPage' => 'penjualan',
            'breadcrumb'  => [
                ['label' => 'Pemesanan Penjualan', 'url' => route('sales.sales_orders.index')],
                ['label' => 'Edit'],
            ],
            'salesOrder' => $salesOrder,
            'paymentTerms' => PaymentTerm::dropdownOptions(),
            'warehouses' => $this->warehouseService->fetchWarehouseData(),
            'products' => $this->productService->fetchProductDataWithUnitCost($companyID),
            'customers' => $this->contactService->fetchContactData('customer'),
            'salesPersons' => $this->contactService->fetchContactData('employee'),
            'cashBankAccounts' => $this->accountService->fetchAccountData(companyID: $companyID, categoryID: AccountCategoryEnum::CASH_BANK->value),
            'accounts' => $this->accountService->fetchAccountData(companyID: $companyID),
            'purchaseOrders' => $this->salesOrderService->fetchLinkablePurchaseOrders($salesOrder->company_id, $salesOrder->id),
        ];
        return view('sales.sales-order.edit', $data);
    }

    public function update(SalesOrderFormRequest $request, int $id)
    {
        try {
            $this->salesOrderService->updateSalesOrder($request, $id);
            return response()->json(['redirect' => route('sales.sales_orders.index'), 'message' => 'Pemesanan penjualan berhasil diperbarui.']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error SalesOrderController@update: ' . $e->getMessage(), [
                'exception' => $e,
                'request' => $this->loggableRequest($request),
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba memperbarui Pemesanan Penjualan. Silakan coba lagi.'], 500);
        }
    }
    
    public function open(int $id)
    {
        try {
            $this->salesOrderService->changeSalesOrderStatus($id, SalesOrderStatus::OPEN->value);
            return response()->json(['message' => 'Pemesanan Penjualan berhasil dibuka.']);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error SalesOrderController@open: ' . $e->getMessage(), [
                'exception' => $e,
                'sales_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba membuka Pemesanan Penjualan. Silakan coba lagi.'], 500);
        }
    }

    public function close(int $id)
    {
        try {
            $this->salesOrderService->changeSalesOrderStatus($id, SalesOrderStatus::CLOSED->value);
            return response()->json(['message' => 'Pemesanan Penjualan berhasil ditutup.']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error SalesOrderController@close: ' . $e->getMessage(), [
                'exception' => $e,
                'sales_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba menutup Pemesanan Penjualan. Silakan coba lagi.'], 500);
        }
    }

    public function revertToDraft(int $id)
    {
        try {
            $this->salesOrderService->revertSalesOrderToDraft($id);
            return response()->json(['message' => 'Pemesanan penjualan berhasil dikembalikan ke draft.']);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error SalesOrderController@revertToDraft: ' . $e->getMessage(), [
                'exception' => $e,
                'sales_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba mengembalikan Pemesanan penjualan ke draft. Silakan coba lagi.'], 500);
        }
    }

    public function updatePurchaseOrders(Request $request, int $id)
    {
        $validated = $request->validate([
            'purchase_order_ids' => 'nullable|array',
            'purchase_order_ids.*' => 'integer|distinct|exists:purchase_orders,id',
        ]);

        try {
            $this->salesOrderService->updateLinkedPurchaseOrders($id, $validated['purchase_order_ids'] ?? []);
            return response()->json(['message' => 'PO terkait berhasil diperbarui.']);
        } catch (ValidationException $e) {
            return response()->json(['message' => collect($e->errors())->flatten()->first(), 'errors' => $e->errors()], 422);
        } catch (HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error SalesOrderController@updatePurchaseOrders: ' . $e->getMessage(), [
                'exception' => $e,
                'sales_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba memperbarui PO terkait. Silakan coba lagi.'], 500);
        }
    }

    public function cancel(int $id)
    {
        try {
            $this->salesOrderService->changeSalesOrderStatus($id, SalesOrderStatus::CANCELLED->value);
            return response()->json(['message' => 'Pemesanan Penjualan berhasil dibatalkan.']);
        } catch (ValidationException | HttpExceptionInterface $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Error SalesOrderController@cancel: ' . $e->getMessage(), [
                'exception' => $e,
                'sales_order_id' => $id,
                'stack_trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['message' => 'Terjadi kesalahan saat mencoba membatalkan Pemesanan Penjualan. Silakan coba lagi.'], 500);
        }
    }
}