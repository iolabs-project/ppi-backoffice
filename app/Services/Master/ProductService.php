<?php

namespace App\Services\Master;

use App\Models\InventoryTransaction;
use App\Models\Product;
use App\Models\ProductBatch;
use App\Models\ProductCategory;
use App\Services\NumberingService;
use App\Services\ProjectedCostService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ProductService
{

    public function fetchProductData(int $companyID)
    {
        $data = Product::with([
            'unit:id,name,symbol',
        ])
            ->select(
                'id',
                'code',
                'name',
                'unit_id'
            )
            ->where('company_id', $companyID)
            ->whereNull('deleted_at')
            ->get();

        return $data;
    }

    public function fetchProductDataWithUnitCost(int $companyID)
    {
        $data = Product::query()
            ->select([
                'products.id',
                'products.code',
                'products.name',
                'products.unit_id',
                'warehouses.id as warehouse_id',
                'warehouses.name as warehouse_name',
                'units.symbol as unit_symbol',
                DB::raw('COALESCE(product_stocks.average_unit_cost, 0) as average_unit_cost'),
            ])
            ->join('warehouses', function ($join) {
                $join->whereColumn('warehouses.company_id', 'products.company_id');
            })
            ->join('units', 'units.id', '=', 'products.unit_id')
            ->leftJoin('product_stocks', function ($join) {
                $join->on('product_stocks.product_id', '=', 'products.id')
                    ->on('product_stocks.warehouse_id', '=', 'warehouses.id');
            })
            ->where('products.company_id', $companyID)
            ->whereNull('products.deleted_at')
            ->whereNull('warehouses.deleted_at')
            ->get();

        // HPP once stock on hand and every Open PO have arrived; a product with no stock still gets its incoming PO cost
        $projection = app(ProjectedCostService::class)->fetchProjectionByWarehouse($companyID);
        $data->each(function ($row) use ($projection) {
            $row->projected_unit_cost = (float) ($projection->get($row->id . '-' . $row->warehouse_id)['projected_unit_cost'] ?? $row->average_unit_cost);
        });

        return $data;
    }
    public function fetchOptionData(Request $request)
    {
        $data = Product::with([
            'unit:id,name,symbol',
        ])
            ->select(
                'id',
                'code',
                'name',
                'unit_id'
            )
            ->where('company_id', config('context.selected_company_id'))
            ->whereNull('deleted_at');

        if ($request->filled('search')) {
            $data->where(function ($query) use ($request) {
                $query->where('code', 'like', '%' . $request->search . '%')
                    ->orWhere('name', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('category_id')) {
            $data->where('category_id', $request->category_id);
        }

        // TODO: Refactor this to handle batches not just stock
        // if ($request->filled('with_stock') && $request->filled('warehouse_id')) {
        //     $warehouseID = $request->warehouse_id;
        //     $subQuery = DB::table('product_stocks')
        //         ->selectRaw('SUM(quantity - reserved_quantity) as available_quantity')
        //         ->where('product_stocks.warehouse_id', $warehouseID);

        //     $data->leftJoinSub($subQuery, 'sub', function ($join) {
        //         $join->on('products.id', '=', 'sub.product_id');
        //     })
        //         ->addSelect('sub.available_quantity as available_quantity');
        // }

        $data = $data->get();

        return $data;
    }

    public function fetchProductTableData(Request $request)
    {
        $data = Product::with([
            'category:id,name',
            'unit:id,name,symbol',
        ])
            ->select(
                'id',
                'code',
                'name',
                'category_id',
                'unit_id',
                'description',
                'deleted_at',
                'batch_prefix'
            )
            ->withExists('batches as has_batches')
            ->where('company_id', config('context.selected_company_id'));

        if ($request->filled('search')) {
            $data->where(function ($query) use ($request) {
                $query->where('code', 'like', '%' . $request->search . '%')
                    ->orWhere('name', 'like', '%' . $request->search . '%');
            });
        }

        if ($request->filled('category_id')) {
            $data->where('category_id', $request->category_id);
        }

        if ($request->filled('status')) {
            if ($request->status === 'active') {
                $data->whereNull('deleted_at');
            } elseif ($request->status === 'inactive') {
                $data->whereNotNull('deleted_at');
            }
        }

        // return $data;
        $data = $data->orderBy('code', 'asc')
            ->paginate($request->input('per_page', 10));

        return $data;
    }

 public function fetchProductTransactionTableData(Request $request, int $companyID)
    {
        $query = InventoryTransaction::with(['productBatch:id,batch_number'])->select(
            'id',
            'product_id',
            'product_batch_id',
            'note',
            'reference_type',
            'reference_id',
            'transaction_date',
            'quantity',
            'unit_cost',
            'total_cost',
            'direction'
        )
            ->where('company_id', $companyID)
            ->where('product_id', $request->product_id);

        if ($request->filled('product_batch_id')) {
            $query->where('product_batch_id', $request->product_batch_id);
        }

        $data = $query->orderBy('transaction_date', 'desc')
            ->paginate($request->input('per_page', 10));

        return $data;


        // return $data;
    }

    public function fetchProductByID(int $id)
    {
        $data = Product::with([
            'category:id,name',
            'unit:id,name,symbol',
        ])
            ->select(
                'id',
                'code',
                'name',
                'category_id',
                'unit_id',
                'description',
                'batch_prefix',
            )
            ->where('company_id', config('context.selected_company_id'))
            ->where('id', $id);

        $data = $data->firstOrFail();

        return $data;
    }

    public function fetchProductBatchByID(int $id)
    {
        return ProductBatch::with([
            'productBatchStocks.warehouse:id,name',
            'goodsReceiptItem.goodsReceipt:id,number',
        ])
            ->where('id', $id)
            ->firstOrFail();
    }

    public function storeProduct(Request $request)
    {
        $checkExistingCode = Product::where('company_id', config('context.selected_company_id'))
            ->where('code', $request->code)
            ->exists();

        if ($checkExistingCode) {
            throw ValidationException::withMessages([
                'code' => 'Kode produk sudah digunakan. Silakan gunakan kode lain.',
            ]);
        }

        $batchPrefix = $this->generateBatchPrefix($request->name);

        Product::create([
            'company_id' => config('context.selected_company_id'),
            'category_id' => $request->category_id,
            'unit_id' => $request->unit_id,
            'code' => $request->filled('code') ? $request->code : $this->generateProductCode(),
            'name' => $request->name,
            'description' => $request->description,
            'batch_prefix' => $batchPrefix,
        ]);
    }

    public function updateProduct(Request $request, int $id)
    {
        $product = Product::findOrFail($id);

        $checkExistingCode = $request->filled('code') && Product::where('company_id', config('context.selected_company_id'))
            ->where('code', $request->code)
            ->where('id', '!=', $product->id)
            ->exists();

        if ($checkExistingCode) {
            throw ValidationException::withMessages([
                'code' => 'Kode produk sudah digunakan. Silakan gunakan kode lain.',
            ]);
        }

        // Batch numbers start with the product code, so it is fixed once a batch exists
        if ($request->filled('code') && $request->code !== $product->code && $product->batches()->exists()) {
            throw ValidationException::withMessages([
                'code' => 'Kode produk tidak dapat diubah karena sudah memiliki batch.',
            ]);
        }

        $product->update([
            'category_id' => $request->category_id,
            'unit_id' => $request->unit_id,
            'code' => $request->filled('code') ? $request->code : $product->code,
            'name' => $request->name,
            'description' => $request->description,
        ]);
    }

    public function toggleProductStatus(int $id)
    {
        Product::where('id', $id)
            ->update([
                'deleted_at' => DB::raw('IF(deleted_at IS NULL, NOW(), NULL)'),
            ]);
    }

    public function fetchProductCategoryData()
    {
        $data = ProductCategory::where('company_id', config('context.selected_company_id'))
            ->select(
                'id',
                'name'
            )
            ->get();

        return $data;
    }

    public function storeProductCategory(Request $request)
    {
        ProductCategory::create([
            'company_id' => config('context.selected_company_id'),
            'name' => $request->name,
            'note' => $request->note,
        ]);
    }

    public function updateProductCategory(Request $request, int $id)
    {
        $productCategory = ProductCategory::where('company_id', config('context.selected_company_id'))
            ->where('id', $id)
            ->firstOrFail();

        $productCategory->update([
            'name' => $request->name,
            'note' => $request->note,
        ]);
    }

    public function fetchProductUnitData()
    {
        $data = DB::table('units')
            ->select(
                'id',
                'name',
                'symbol'
            )
            ->where('deleted_at', null)
            ->get();

        return $data;
    }

    // First letter + following consonants of the name, e.g. "Katul" → "KTL", "Gula" → "GLU"
    public function generateBatchPrefix(string $name): string
    {
        return app(NumberingService::class)->batchPrefix($name);
    }

    // Next "PRD-001" style code for the selected company
    public function generateProductCode(): string
    {
        return app(NumberingService::class)->masterCode('product', Product::class);
    }

    // Next "{PRODUCT CODE}-{YYMMDD}-01" batch number, counted per product per receipt date
    public function generateBatchNumber(int $productID, int $companyID, $date = null): string
    {
        $product = Product::where('id', $productID)
            ->where('company_id', $companyID)
            ->firstOrFail();

        return app(NumberingService::class)->batchNumber($product->code, $productID, $companyID, $date);
    }
}
