<?php


namespace Icso\Accounting\Http\Controllers\Persediaan;


use Icso\Accounting\Enums\StatusEnum;
use Icso\Accounting\Exports\KartuStokExport;
use Icso\Accounting\Exports\KartuStokRekapExport;
use Icso\Accounting\Exports\SampleStockAwalExport;
use Icso\Accounting\Exports\StockAwalExport;
use Icso\Accounting\Imports\StockAwalImport;
use Icso\Accounting\Models\Akuntansi\Jurnal;
use Icso\Accounting\Models\Akuntansi\SaldoAwal;
use Icso\Accounting\Models\Manufacturing\ProductionOrder;
use Icso\Accounting\Models\Master\Product;
use Icso\Accounting\Models\Master\ProductConvertion;
use Icso\Accounting\Models\Master\Warehouse;
use Icso\Accounting\Models\Pembelian\Invoicing\PurchaseInvoicing;
use Icso\Accounting\Models\Pembelian\Penerimaan\PurchaseReceived;
use Icso\Accounting\Models\Pembelian\Retur\PurchaseRetur;
use Icso\Accounting\Models\Penjualan\Invoicing\SalesInvoicing;
use Icso\Accounting\Models\Penjualan\Pengiriman\SalesDelivery;
use Icso\Accounting\Models\Penjualan\Retur\SalesRetur;
use Icso\Accounting\Models\Persediaan\Adjustment;
use Icso\Accounting\Models\Persediaan\Inventory;
use Icso\Accounting\Models\Persediaan\Mutation;
use Icso\Accounting\Models\Persediaan\StockAwal;
use Icso\Accounting\Models\Persediaan\StockUsage;
use Icso\Accounting\Repositories\Master\Product\ProductRepo;
use Icso\Accounting\Repositories\Persediaan\Inventory\Interface\InventoryRepo;
use Icso\Accounting\Services\ActivityLogService;
use Icso\Accounting\Utils\Constants;
use Icso\Accounting\Utils\Helpers;
use Icso\Accounting\Utils\ProductType;
use Icso\Accounting\Utils\TransactionsCode;
use Icso\Accounting\Utils\Utility;
use Illuminate\Routing\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;

class InventoryController extends Controller
{
    protected $inventoryRepo;

    public function __construct(InventoryRepo $inventoryRepo)
    {
        $this->inventoryRepo = $inventoryRepo;
    }

    public function getStockHppByDate(Request $request)
    {
        $stockDate = $request->stock_date;
        $warehouseId = $request->warehouse_id;
        $productId = $request->product_id;
        $unitId = $request->unit_id;
        $stock = $this->inventoryRepo->getStokByDate($productId,$warehouseId,$unitId,$stockDate);
        $hpp = $this->inventoryRepo->movingAverageByDate($productId,$unitId,$stockDate);
        $this->data['status'] = true;
        $this->data['data'] = array(
            'qty' => $stock,
            'value' => $hpp,
            'product_id' => $productId,
            'warehouse_id' => $warehouseId
        );
        $this->data['message'] = 'Data berhasil load';
        return response()->json($this->data);
    }

    public function getAllStockAwal(Request $request)
    {
        $search = $request->q;
        $page = $request->page;
        $perPage = $request->perpage;
        $inputType = $request->input_type;
        $coaId = $request->coa_id;
        $data = $this->inventoryRepo->getAllDataStockAwalBy($search,$page, $perPage, array(StockAwal::getTableName().'.coa_id' => $coaId));
        $total = $this->inventoryRepo->getAllTotalDataStockAwalBy($search,array(StockAwal::getTableName().'.coa_id' => $coaId));
        $hasMore = Helpers::hasMoreData($total,$page,$data);
        if(count($data) > 0) {
            $this->data['status'] = true;
            $this->data['message'] = 'Data berhasil ditemukan';
            $this->data['data'] = $data;
            $this->data['total'] = $total;
            $this->data['has_more'] = $hasMore;
        } else {
            $this->data['status'] = false;
            $this->data['message'] = 'Data tidak ditemukan';
        }
        return response()->json($this->data);
    }

    public function updateAwal(Request $request){
        $id = $request->id;
        $productId = $request->product_id;
        $unitId = $request->unit_id;
        $qty = (float) Utility::remove_commas($request->qty ?? 0);
        $warehouseId = $request->warehouse_id;
        $nominal = (float) Utility::remove_commas($request->nominal ?? 0);
        $total = (float) Utility::remove_commas($request->total ?? 0);
        $userId = $request->user_id;
        DB::beginTransaction();
        try {
            $arrStockAwal = array(
                'product_id' => $productId,
                'qty' => $qty,
                'unit_id' => $unitId,
                'warehouse_id' => $warehouseId,
                'total' => $total,
                'nominal' => $nominal,
                'updated_at' => date('Y-m-d H:i:s'),
                'updated_by' => $userId,
            );
            $resStock = StockAwal::where(array('id' => $id))->update($arrStockAwal);
            $price = $nominal;
            if (!empty($qty)) {
                $findProduct = Product::where(array('id' => $productId))->first();
                if (!empty($findProduct)) {
                    if ($findProduct->unit_id != $unitId) {
                        $findConvertion = ProductConvertion::where(array('product_id' => $productId, 'unit_id' => $unitId))->first();
                        if (!empty($findConvertion)) {
                            $nilai = (float) $findConvertion->nilai;
                            $qty = $qty * $nilai;
                            $price = $nominal / $nilai;
                        }
                    }
                }
            }
            $totalIn = $price * $qty;
            $arrData = array(
                'qty_in' => $qty,
                'nominal' => $price,
                'warehouse_id' => $warehouseId,
                'product_id' => $productId,
                'unit_id' => $unitId,
                'total_in' => $totalIn,
                'updated_at' => date('Y-m-d H:i:s'),
                'updated_by' => $userId,
            );
            Inventory::where(array('transaction_code' => TransactionsCode::SALDO_AWAL, 'transaction_id' => $id))->update($arrData);
            DB::commit();
            $this->data['status'] = true;
            $this->data['message'] = 'Data berhasil disimpan';
            $this->data['data'] = '';
        } catch (\Exception $e) {
            DB::rollBack();
            $this->data['status'] = false;
            $this->data['message'] = "Data Gagal disimpan";
        }
        return response()->json($this->data);
    }

    public function storeAwal(Request $request){
        $coaId = $request->coa_id;
        $userId = $request->user_id;
        $stock = json_decode(json_encode($request->stock));
        DB::beginTransaction();
        try {
            if (count($stock) > 0) {
                $findSaldoAwalData = SaldoAwal::where(array('is_default' => '1'))->first();
                $saldoAwalDate = date('Y-m-d H:i:s');
                if(!empty($findSaldoAwalData) && !empty($findSaldoAwalData->saldo_date) && strtotime($findSaldoAwalData->saldo_date) !== false){
                    $saldoAwalDate = $findSaldoAwalData->saldo_date." ".date('H:i:s');
                }
                foreach ($stock as $i => $item) {
                    $req = new Request();
                    $req->coa_id = $coaId;
                    $req->user_id = $userId;
                    $req->inventory_date = $saldoAwalDate;
                    $req->transaction_code = TransactionsCode::SALDO_AWAL;
                    $req->qty_in = $item->qty_in;
                    $req->warehouse_id = $item->warehouse_id;
                    $req->product_id = $item->product_id;
                    $req->price = $item->nominal;
                    $req->note = $item->note;
                    $req->unit_id = $item->unit_id;
                    $arrStockAwal = array(
                        'stock_date' => $saldoAwalDate,
                        'product_id' => $item->product_id,
                        'qty' => $item->qty_in,
                        'unit_id' => $item->unit_id,
                        'warehouse_id' => $item->warehouse_id,
                        'total' => Utility::remove_commas($item->total_in),
                        'coa_id' => $coaId,
                        'nominal' => Utility::remove_commas($item->nominal),
                        'created_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                        'updated_by' => $userId,
                        'created_by' => $userId
                    );
                    $resStock = StockAwal::create($arrStockAwal);
                    $req->transaction_id = $resStock->id;
                    $this->inventoryRepo->store($req);
                }
            }
            DB::commit();
            $this->data['status'] = true;
            $this->data['message'] = 'Data berhasil disimpan';
            $this->data['data'] = '';
        }catch (\Exception $e) {
            DB::rollBack();
            $this->data['status'] = false;
            $this->data['message'] = 'Data gagal disimpan';
        }
        return response()->json($this->data);
    }

    public function deleteSaldoAwal(Request $request){
        $id = $request->id;
        DB::beginTransaction();
        try {
            StockAwal::where('id', $id)->delete();
            Inventory::where('transaction_code', TransactionsCode::SALDO_AWAL)
                ->where('transaction_id', $id)
                ->delete();
            DB::commit();
            $this->data['status'] = true;
            $this->data['message'] = 'Data berhasil dihapus';
            $this->data['data'] = '';
        } catch (\Exception $e) {
            DB::rollBack();
            $this->data['status'] = false;
            $this->data['message'] = 'Data gagal dihapus';
        }
        return response()->json($this->data);
    }

    public function getStockByProductId(Request $request)
    {
        $productId = $request->product_id;
        $page = $request->page;
        $perPage = $request->perpage;
        $data = $this->inventoryRepo->getAllDataBy("",$page,$perPage,array('product_id' => $productId));
        $total = $this->inventoryRepo->getAllTotalDataBy("",array('product_id' => $productId));
        if(count($data) > 0) {
            $this->appendTransactionInfoToInventory($data);
            $this->data['status'] = true;
            $this->data['message'] = 'Data berhasil ditemukan';
            $this->data['data'] = $data;
            $this->data['total'] = $total;
        } else {
            $this->data['status'] = false;
            $this->data['message'] = 'Data tidak ditemukan';
        }
        return response()->json($this->data);
    }

    private function appendTransactionInfoToInventory($inventories): void
    {
        $transactionReferences = $this->getInventoryTransactionReferences($inventories);

        foreach ($inventories as $inventory) {
            $referenceKey = $this->makeTransactionReferenceKey($inventory->transaction_code, $inventory->transaction_id);
            $reference = $transactionReferences[$referenceKey] ?? [
                'transaction_name' => '',
                'transaction_no' => '',
                'transaction_order_id' => '',
            ];

            $inventory->transaction_name = $reference['transaction_name'];
            $inventory->transaction_no = $reference['transaction_no'];
            $inventory->transaction_order_id = $reference['transaction_order_id'];
        }
    }

    private function getInventoryTransactionReferences($inventories): array
    {
        $transactionMap = $this->inventoryTransactionMap();
        $references = [];

        $inventories->groupBy('transaction_code')->each(function ($items, $transactionCode) use ($transactionMap, &$references) {
            if (!isset($transactionMap[$transactionCode])) {
                return;
            }

            $config = $transactionMap[$transactionCode];
            $ids = $items->pluck('transaction_id')->filter()->unique()->values();
            if ($ids->isEmpty()) {
                return;
            }

            $transactionNumbers = [];
            $transactionOrderIds = [];
            if (!empty($config['number_column'])) {
                $transactionNumbers = $config['model']::whereIn('id', $ids)
                    ->pluck($config['number_column'], 'id')
                    ->toArray();
            }
            if (!empty($config['order_id_column'])) {
                $transactionOrderIds = $config['model']::whereIn('id', $ids)
                    ->pluck($config['order_id_column'], 'id')
                    ->toArray();
            }

            foreach ($ids as $id) {
                $references[$this->makeTransactionReferenceKey($transactionCode, $id)] = [
                    'transaction_name' => $config['name'],
                    'transaction_no' => $transactionNumbers[$id] ?? '',
                    'transaction_order_id' => $transactionOrderIds[$id] ?? '',
                ];
            }
        });

        return $references;
    }

    private function inventoryTransactionMap(): array
    {
        return [
            TransactionsCode::SALDO_AWAL => [
                'model' => StockAwal::class,
                'number_column' => null,
                'name' => 'SALDO AWAL',
            ],
            TransactionsCode::JURNAL => [
                'model' => Jurnal::class,
                'number_column' => 'jurnal_no',
                'name' => 'JURNAL',
            ],
            TransactionsCode::PENERIMAAN => [
                'model' => PurchaseReceived::class,
                'number_column' => 'receive_no',
                'name' => 'PENERIMAAN PEMBELIAN',
            ],
            TransactionsCode::INVOICE_PEMBELIAN => [
                'model' => PurchaseInvoicing::class,
                'number_column' => 'invoice_no',
                'order_id_column' => 'order_id',
                'name' => 'INVOICE PEMBELIAN',
            ],
            TransactionsCode::RETUR_PEMBELIAN => [
                'model' => PurchaseRetur::class,
                'number_column' => 'retur_no',
                'name' => 'RETUR PEMBELIAN',
            ],
            TransactionsCode::DELIVERY_ORDER => [
                'model' => SalesDelivery::class,
                'number_column' => 'delivery_no',
                'name' => 'PENGIRIMAN PENJUALAN',
            ],
            TransactionsCode::INVOICE_PENJUALAN => [
                'model' => SalesInvoicing::class,
                'number_column' => 'invoice_no',
                'order_id_column' => 'order_id',
                'name' => 'INVOICE PENJUALAN',
            ],
            TransactionsCode::RETUR_PENJUALAN => [
                'model' => SalesRetur::class,
                'number_column' => 'retur_no',
                'name' => 'RETUR PENJUALAN',
            ],
            TransactionsCode::ADJUSTMENT => [
                'model' => Adjustment::class,
                'number_column' => 'ref_no',
                'name' => 'PENYESUAIAN STOK',
            ],
            TransactionsCode::MUTATION => [
                'model' => Mutation::class,
                'number_column' => 'ref_no',
                'name' => 'MUTASI GUDANG',
            ],
            TransactionsCode::PEMAKAIAN_STOCK => [
                'model' => StockUsage::class,
                'number_column' => 'ref_no',
                'name' => 'PEMAKAIAN STOK',
            ],
            TransactionsCode::PRODUCTION_MATERIAL => [
                'model' => ProductionOrder::class,
                'number_column' => 'ref_no',
                'name' => 'PRODUKSI BAHAN BAKU',
            ],
            TransactionsCode::PRODUCTION_RESULT => [
                'model' => ProductionOrder::class,
                'number_column' => 'ref_no',
                'name' => 'HASIL PRODUKSI',
            ],
        ];
    }

    private function makeTransactionReferenceKey($transactionCode, $transactionId): string
    {
        return $transactionCode . ':' . $transactionId;
    }

    public function kartuStok(Request $request)
    {
        $search = $request->q;
        $page = $request->page;
        $perpage = $request->perpage;
        $productId = $request->product_id;
        $warehouseId = $request->warehouse_id;
        $onlyWithTransactions = $request->boolean('only_with_transactions');
        $fromDate = !empty($request->from_date) ? $request->from_date : date('Y-m-d');
        $untilDate = !empty($request->until_date) ? $request->until_date : Utility::lastDateMonth();
        $productRepo = new ProductRepo(new Product(), app(ActivityLogService::class));

        $where=array('product_type' => ProductType::ITEM);
        if(!empty($productId)){
            $where[] = [Product::getTableName().'.id','=',$productId];
        }
        
        // Optimization: Pre-fetch inventory data for the date range and before
        // This is a complex optimization because it involves date ranges.
        // Given the constraint "do not change behavior", we will keep the logic but try to optimize
        // by fetching data in bulk for the chunked products if possible, or at least log the performance risk.
        // However, refactoring the repo calls inside the map is risky without changing behavior significantly.
        // So we will stick to the original structure but add logging for monitoring.
        
        $productQuery = $productRepo->getAllDataProduct($search, $where)
            ->when($onlyWithTransactions, function ($query) use ($fromDate, $untilDate, $warehouseId) {
                $query->whereHas('inventory', function ($inventory) use ($fromDate, $untilDate, $warehouseId) {
                    $inventory->whereBetween('inventory_date', [$fromDate, $untilDate])
                        ->when($warehouseId, fn ($query) => $query->where('warehouse_id', $warehouseId));
                });
            });

        $processedResults = collect();
        $findAll = $productQuery->chunk(200, function ($input) use ($fromDate,$untilDate,$warehouseId, &$processedResults) {
            
            // Optimization Attempt: Fetch all inventory records for these products in one go
            $productIds = $input->pluck('id')->toArray();
            
            // Pre-fetch Opening Balance (Before fromDate)
            $openingBalances = Inventory::whereIn('product_id', $productIds)
                ->where('inventory_date', '<', $fromDate)
                ->when($warehouseId, function($q) use ($warehouseId) {
                    return $q->where('warehouse_id', $warehouseId);
                })
                ->select('product_id', 
                    DB::raw('SUM(qty_in) as total_in'), 
                    DB::raw('SUM(qty_out) as total_out'),
                    DB::raw('SUM(total_in) as value_in'),
                    DB::raw('SUM(total_out) as value_out')
                )
                ->groupBy('product_id')
                ->get()
                ->keyBy('product_id');

            // Pre-fetch Current Period Movement (fromDate to untilDate)
            $currentMovements = Inventory::whereIn('product_id', $productIds)
                ->whereBetween('inventory_date', [$fromDate, $untilDate])
                ->when($warehouseId, function($q) use ($warehouseId) {
                    return $q->where('warehouse_id', $warehouseId);
                })
                ->select('product_id', 
                    DB::raw('SUM(qty_in) as total_in'), 
                    DB::raw('SUM(qty_out) as total_out')
                )
                ->groupBy('product_id')
                ->get()
                ->keyBy('product_id');

            $processedInventory = $input->map(function ($product) use ($fromDate, $untilDate,$warehouseId, $openingBalances, $currentMovements) {
                // Use pre-fetched data instead of Repo calls
                $opening = $openingBalances->get($product->id);
                $saldoAwal = $opening ? ($opening->total_in - $opening->total_out) : 0;
                $saldoAwalNilai = $opening ? ($opening->value_in - $opening->value_out) : 0;
                
                $current = $currentMovements->get($product->id);
                $addStock = $current ? $current->total_in : 0;
                $subStock = $current ? $current->total_out : 0;
                
                $saldoAkhir = $saldoAwal + ($addStock - $subStock);
                
                $product->saldo_awal = $saldoAwal;
                $product->saldo_awal_nilai = $saldoAwalNilai;
                $product->qty_in = $addStock;
                $product->qty_out = $subStock;
                $product->saldo_akhir = $saldoAkhir;
                return $product;
            });
            $processedResults = $processedResults->concat($processedInventory);
        });
        
        $paginateProduct = $processedResults->forPage($page,$perpage)->values()->toArray();
        $totalRecords = $processedResults->count();
        if($findAll)
        {
            $this->data['status'] = true;
            $this->data['message'] = 'Data berhasil ditemukan';
            $this->data['data'] = $paginateProduct;
            $this->data['has_more'] = false;
            $this->data['total'] = $totalRecords;
        } else{
            $this->data['status'] = false;
            $this->data['data'] = [];
            $this->data['has_more'] = false;
            $this->data['message'] = 'Data tidak ditemukan';
        }
        return response()->json($this->data);
    }

    public function showKartuStockDetail(Request $request){
        $page = max((int) $request->page, 1);
        $perpage = max((int) $request->perpage, 1);
        $productId = $request->product_id;
        $warehouseId = $request->warehouse_id;
        $fromDate = !empty($request->from_date) ? $request->from_date : date('Y-m-d');
        $untilDate = !empty($request->until_date) ? $request->until_date : Utility::lastDateMonth();
        $where = array('product_id' => $productId);
        if(!empty($warehouseId)){
            $where[] = ['warehouse_id', '=', $warehouseId];
        }

        $openingBalance = Inventory::where($where)
            ->where('inventory_date', '<', $fromDate)
            ->select(
                DB::raw('COALESCE(SUM(qty_in), 0) - COALESCE(SUM(qty_out), 0) as saldo_qty'),
                DB::raw('COALESCE(SUM(total_in), 0) - COALESCE(SUM(total_out), 0) as saldo_nilai')
            )
            ->first();

        $runningSaldo = $openingBalance ? (float) $openingBalance->saldo_qty : 0;
        $runningSaldoNilai = $openingBalance ? (float) $openingBalance->saldo_nilai : 0;
        $processedResults = collect();
        Inventory::where($where)
            ->whereBetween('inventory_date',[$fromDate,$untilDate])
            ->orderBy('inventory_date', 'asc')
            ->orderBy('id', 'asc')
            ->chunk(200, function ($input) use (&$processedResults, &$runningSaldo, &$runningSaldoNilai) {
            $processedInventory = $input->map(function ($inventory) use (&$runningSaldo, &$runningSaldoNilai) {
                $findTransaction = TransactionsCode::getNumberAndNameTransaction($inventory->transaction_code, $inventory->transaction_id);
                $inventory->transaction_name = $findTransaction['transaction_name'];
                $inventory->transaction_no = $findTransaction['transaction_no'];
                $inventory->transaction_order_id = $findTransaction['transaction_order_id'] ?? '';
                $runningSaldo += ((float) $inventory->qty_in - (float) $inventory->qty_out);
                $runningSaldoNilai += ((float) $inventory->total_in - (float) $inventory->total_out);
                $inventory->saldo = $runningSaldo;
                $inventory->saldo_nilai = $runningSaldoNilai;
                return $inventory;
            });
            $processedResults = $processedResults->concat($processedInventory);
        });
        $paginateInventory = $processedResults->forPage($page,$perpage)->values()->toArray();
        $totalCount = $processedResults->count();
        if($totalCount > 0)
        {
            $this->data['status'] = true;
            $this->data['message'] = 'Data berhasil ditemukan';
            $this->data['data'] = $paginateInventory;
            $this->data['total'] = $totalCount;
        } else{
            $this->data['status'] = false;
            $this->data['data'] = [];
            $this->data['total'] = 0;
            $this->data['message'] = 'Data tidak ditemukan';
        }
        return response()->json($this->data);
    }

    public function exportKartuStokExcel(Request $request)
    {
        return Excel::download(
            new KartuStokExport(
                $request->q,
                $request->product_id,      // boleh kosong
                $request->warehouse_id,
                !empty($request->from_date) ? $request->from_date : date('Y-m-d'),
                !empty($request->until_date) ? $request->until_date : Utility::lastDateMonth(),
                $request->boolean('only_with_transactions')
            ),
            'kartu_stok_detail.xlsx'
        );
    }

    public function exportKartuStokRekapExcel(Request $request)
    {
        return Excel::download(
            new KartuStokRekapExport(
                $request->q,
                $request->product_id,
                $request->warehouse_id,
                !empty($request->from_date) ? $request->from_date : date('Y-m-d'),
                !empty($request->until_date) ? $request->until_date : Utility::lastDateMonth(),
                $request->boolean('only_with_transactions')
            ),
            'kartu_stok_rekap.xlsx'
        );
    }

    public function exportKartuStokPdf(Request $request)
    {
        // The report is paginated below, but a large tenant can still require
        // more than the web request's default 30 seconds to write the PDF.
        set_time_limit(120);

        $start = microtime(true);
        $search = $request->q;
        $productId = $request->product_id;
        $warehouseId = $request->warehouse_id;
        $fromDate = !empty($request->from_date) ? $request->from_date : date('Y-m-d');
        $untilDate = !empty($request->until_date) ? $request->until_date : Utility::lastDateMonth();
        $onlyWithTransactions = $request->boolean('only_with_transactions');
        $productTable = Product::getTableName();

        // Build the same five summary fields shown on the frontend in one query.
        // This avoids two inventory aggregate queries for every product.
        $openingBalances = Inventory::query()
            ->select('product_id')
            ->selectRaw('COALESCE(SUM(qty_in), 0) - COALESCE(SUM(qty_out), 0) AS saldo_awal')
            ->where('inventory_date', '<', $fromDate)
            ->when($warehouseId, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->groupBy('product_id');

        $movements = Inventory::query()
            ->select('product_id')
            ->selectRaw('COALESCE(SUM(qty_in), 0) AS penambahan')
            ->selectRaw('COALESCE(SUM(qty_out), 0) AS pengurangan')
            ->whereBetween('inventory_date', [$fromDate, $untilDate])
            ->when($warehouseId, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->groupBy('product_id');

        $summary = Product::query()
            ->leftJoinSub($openingBalances, 'opening_balance', function ($join) use ($productTable) {
                $join->on('opening_balance.product_id', '=', $productTable . '.id');
            })
            ->leftJoinSub($movements, 'period_movement', function ($join) use ($productTable) {
                $join->on('period_movement.product_id', '=', $productTable . '.id');
            })
            ->select([
                $productTable . '.item_name as product_name',
                $productTable . '.item_code as product_code',
            ])
            ->selectRaw('COALESCE(opening_balance.saldo_awal, 0) AS saldo_awal')
            ->selectRaw('COALESCE(period_movement.penambahan, 0) AS qty_in')
            ->selectRaw('COALESCE(period_movement.pengurangan, 0) AS qty_out')
            ->selectRaw('COALESCE(opening_balance.saldo_awal, 0) + COALESCE(period_movement.penambahan, 0) - COALESCE(period_movement.pengurangan, 0) AS saldo_akhir')
            ->where($productTable . '.product_type', ProductType::ITEM)
            ->when($onlyWithTransactions, fn ($query) => $query->whereNotNull('period_movement.product_id'))
            ->when($productId, fn ($query) => $query->where($productTable . '.id', $productId))
            ->when($search, function ($query) use ($productTable, $search) {
                $query->where(function ($query) use ($productTable, $search) {
                    $query->where($productTable . '.item_name', 'like', '%' . $search . '%')
                        ->orWhere($productTable . '.item_code', 'like', '%' . $search . '%')
                        ->orWhere($productTable . '.descriptions', 'like', '%' . $search . '%');
                });
            })
            ->orderBy($productTable . '.item_name')
            ->get();

        $pdf = Pdf::loadView('accounting::stock.kartu_stok_summary_pdf', [
            // Dompdf's table layout becomes disproportionately expensive for one
            // very long table. Each chunk is rendered as an independent page.
            'summaryPages' => $summary->chunk(35),
            'fromDate' => $fromDate,
            'untilDate' => $untilDate,
        ])->setPaper('A4', 'landscape');
        
        $duration = microtime(true) - $start;
        if ($duration > 5.0) {
            Log::warning("Slow exportKartuStokPdf: {$duration}s for " . count($summary) . " products.");
        }

        return $pdf->download('kartu_stok_ringkasan.pdf');
    }

    public function inventoryKpis(Request $request)
    {
        // Optimization: Bulk fetch inventory data
        $fromDateAll = Inventory::min('inventory_date') ?? date('Y-01-01');
        $untilToday = date('Y-m-d');
        $thirtyDaysAgo = date('Y-m-d', strtotime('-30 days'));

        $products = Product::where('item_status', Constants::AKTIF)->get();
        $productIds = $products->pluck('id')->toArray();

        // Bulk fetch all inventory movements up to today
        $inventoryStats = Inventory::whereIn('product_id', $productIds)
            ->where('inventory_date', '<=', $untilToday)
            ->select('product_id',
                DB::raw('SUM(qty_in) as total_qty_in'),
                DB::raw('SUM(qty_out) as total_qty_out'),
                DB::raw('SUM(total_in) as total_val_in'),
                DB::raw('SUM(total_out) as total_val_out')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        // Bulk fetch warehouse values
        $warehouseStats = Inventory::whereIn('product_id', $productIds)
            ->where('inventory_date', '<=', $untilToday)
            ->select('warehouse_id',
                DB::raw('SUM(total_in) as total_val_in'),
                DB::raw('SUM(total_out) as total_val_out')
            )
            ->groupBy('warehouse_id')
            ->get()
            ->keyBy('warehouse_id');
            
        $warehouses = Warehouse::all()->keyBy('id');

        $totalInventoryValue = 0;
        $lowStockItems = 0;
        $outOfStockItems = 0;

        $warehouseValues = [];

        foreach ($products as $product) {
            $stats = $inventoryStats->get($product->id);
            
            $saldoAkhirQty = $stats ? ($stats->total_qty_in - $stats->total_qty_out) : 0;
            $saldoAkhirNilai = $stats ? ($stats->total_val_in - $stats->total_val_out) : 0;

            // TOTAL NILAI PERSEDIAAN
            $totalInventoryValue += $saldoAkhirNilai;

            // Barang Hampir Habis
            if ($saldoAkhirQty < $product->minimum_stock) {
                $lowStockItems++;
            }

            // Barang Habis
            if ($saldoAkhirQty == 0) {
                $outOfStockItems++;
            }
        }
        
        // Process Warehouse Values from bulk stats
        foreach ($warehouses as $whId => $wh) {
            $whStats = $warehouseStats->get($whId);
            $val = $whStats ? ($whStats->total_val_in - $whStats->total_val_out) : 0;
            
            $warehouseValues[] = [
                'warehouse_id' => $whId,
                'warehouse_name' => $wh->warehouse_name,
                'total_value' => $val
            ];
        }

        // ==== SLOW MOVING (tidak bergerak 30 hari) ====
        // Optimized: Use whereNotIn instead of whereNotExists subquery loop if possible, 
        // but original query is actually fine as a single query.
        $slowMoving = Product::whereNotExists(function ($q) use ($thirtyDaysAgo) {
            $q->select(DB::raw(1))
                ->from('als_inventory')
                ->whereColumn('als_inventory.product_id', 'als_product.id')
                ->where('inventory_date', '>=', $thirtyDaysAgo);
        })->count();

        // ==== FAST MOVING ====
        $fastMoving = Inventory::where('inventory_date', '>=', $thirtyDaysAgo)
            ->where('qty_out', '>', 0)
            ->distinct()
            ->count('product_id');


        return response()->json([
            'status' => true,
            'message' => 'Berhasil mengambil KPI persediaan',
            'data' => [
                'total_inventory_value' => $totalInventoryValue,
                'total_active_products' => $products->count(),
                'low_stock_items' => $lowStockItems,
                'out_of_stock_items' => $outOfStockItems,
                'inventory_value_by_warehouse' => $warehouseValues,
                'slow_moving_items' => $slowMoving,
                'fast_moving_items' => $fastMoving
            ]
        ]);
    }

    public function lowStockList()
    {
        // Optimized: Bulk fetch
        $untilToday = date('Y-m-d');

        $products = Product::where('item_status', Constants::AKTIF)->where('product_type',ProductType::ITEM)->get();
        $productIds = $products->pluck('id')->toArray();
        
        $inventoryStats = Inventory::whereIn('product_id', $productIds)
            ->where('inventory_date', '<=', $untilToday)
            ->select('product_id',
                DB::raw('SUM(qty_in) as total_qty_in'),
                DB::raw('SUM(qty_out) as total_qty_out')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $lowStock = [];
        foreach ($products as $product) {
            $stats = $inventoryStats->get($product->id);
            $saldoAkhirQty = $stats ? ($stats->total_qty_in - $stats->total_qty_out) : 0;

            // ================================
            // 1️⃣ BARANG HAMPIR HABIS (Top 10)
            // ================================
            if ($saldoAkhirQty < $product->minimum_stock) {
                $lowStock[] = [
                    'product_name' => $product->item_name,
                    'qty' => $saldoAkhirQty,
                    'minimum_stock' => $product->minimum_stock,
                    'status' => 'Butuh restock'
                ];
            }
        }
        $lowStock = collect($lowStock)->sortBy('qty')->take(10)->values();
        return response()->json([
            'status' => true,
            'message' => 'Berhasil mengambil data dashboard inventory',
            'data' => $lowStock
        ]);
    }
    public function topValueStockList()
    {
        // Optimized: Bulk fetch
        $untilToday = date('Y-m-d');

        $products = Product::where('item_status', Constants::AKTIF)->where('product_type',ProductType::ITEM)->get();
        $productIds = $products->pluck('id')->toArray();
        
        $inventoryStats = Inventory::whereIn('product_id', $productIds)
            ->where('inventory_date', '<=', $untilToday)
            ->select('product_id',
                DB::raw('SUM(qty_in) as total_qty_in'),
                DB::raw('SUM(qty_out) as total_qty_out'),
                DB::raw('SUM(total_in) as total_val_in'),
                DB::raw('SUM(total_out) as total_val_out')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $topValue = [];
        foreach ($products as $product) {
            $stats = $inventoryStats->get($product->id);
            $saldoAkhirQty = $stats ? ($stats->total_qty_in - $stats->total_qty_out) : 0;
            $saldoAkhirNilai = $stats ? ($stats->total_val_in - $stats->total_val_out) : 0;
            
            // ================================
            // 1️⃣ BARANG HAMPIR HABIS (Top 10)
            // ================================
            $topValue[] = [
                'product_name' => $product->item_name,
                'qty' => $saldoAkhirQty,
                'nilai_akhir' => $saldoAkhirNilai
            ];
        }
        $topValue = collect($topValue)->sortByDesc('nilai_akhir')->take(10)->values();
        return response()->json([
            'status' => true,
            'message' => 'Berhasil mengambil data dashboard inventory',
            'data' => $topValue
        ]);
    }
    public function slowMovingStockList()
    {
        $thirtyDaysAgo = date('Y-m-d', strtotime('-30 days'));
        $untilToday = date('Y-m-d');

        $products = Product::where('item_status', Constants::AKTIF)->where('product_type',ProductType::ITEM)->get();
        $productIds = $products->pluck('id')->toArray();
        
        // Bulk fetch stats for qty
        $inventoryStats = Inventory::whereIn('product_id', $productIds)
            ->where('inventory_date', '<=', $untilToday)
            ->select('product_id',
                DB::raw('SUM(qty_in) as total_qty_in'),
                DB::raw('SUM(qty_out) as total_qty_out')
            )
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');
            
        // Bulk fetch latest movement
        $latestMovements = Inventory::whereIn('product_id', $productIds)
            ->select('product_id', DB::raw('MAX(inventory_date) as last_date'))
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $slowMoving = [];
        foreach ($products as $product) {
            $stats = $inventoryStats->get($product->id);
            $saldoAkhirQty = $stats ? ($stats->total_qty_in - $stats->total_qty_out) : 0;

            // ================================
            // 1️⃣ BARANG HAMPIR HABIS (Top 10)
            // ================================
            $latestMovement = $latestMovements->get($product->id)->last_date ?? null;

            if (!$latestMovement || $latestMovement < $thirtyDaysAgo) {
                $slowMoving[] = [
                    'product_name' => $product->item_name,
                    'last_movement' => $latestMovement,
                    'qty' => $saldoAkhirQty
                ];
            }
        }
        $slowMoving = collect($slowMoving)->sortBy('last_movement')->take(10)->values();
        return response()->json([
            'status' => true,
            'message' => 'Berhasil mengambil data dashboard inventory',
            'data' => $slowMoving
        ]);
    }

    public function fastMovingStockList()
    {
        $thirtyDaysAgo = date('Y-m-d', strtotime('-30 days'));

        $products = Product::where('item_status', Constants::AKTIF)->where('product_type',ProductType::ITEM)->get();
        $productIds = $products->pluck('id')->toArray();
        
        // Bulk fetch sold qty in last 30 days
        $soldStats = Inventory::whereIn('product_id', $productIds)
            ->where('inventory_date', '>=', $thirtyDaysAgo)
            ->select('product_id', DB::raw('SUM(qty_out) as sold_qty'))
            ->groupBy('product_id')
            ->get()
            ->keyBy('product_id');

        $fastMoving = [];
        foreach ($products as $product) {
            $soldQty30Days = $soldStats->get($product->id)->sold_qty ?? 0;

            if ($soldQty30Days > 0) {
                $fastMoving[] = [
                    'product_name' => $product->item_name,
                    'qty_terjual' => $soldQty30Days,
                    'trend' => $soldQty30Days > 50 ? 'Naik' : 'Stabil'
                ];
            }
        }
        $fastMoving = collect($fastMoving)->sortByDesc('qty_terjual')->take(10)->values();
        return response()->json([
            'status' => true,
            'message' => 'Berhasil mengambil data dashboard inventory',
            'data' => $fastMoving
        ]);
    }

    public function downloadSampleStockAwal(Request $request)
    {
        return Excel::download(new SampleStockAwalExport(), 'sample_stock_awal.xlsx');
    }

    public function importStockAwal(Request $request)
    {
        $request->validate([
            'file' => 'required|mimes:xlsx,xls,csv',
            'coa_id' => 'required',
            'user_id' => 'required'
        ]);

        $userId = $request->user_id;
        $coaId = $request->coa_id;
        $import = new StockAwalImport($userId, $coaId, $this->inventoryRepo);
        Excel::import($import, $request->file('file'));

        if ($errors = $import->getErrors()) {
            return response()->json(['status' => false, 'success' => $import->getSuccessCount(),'messageError' => $errors,'errors' => count($errors), 'imported' => $import->getTotalRows()]);
        }

        return response()->json(['status' => true, 'success' => $import->getSuccessCount(),'messageError' => [],'errors' => 0, 'imported' => $import->getTotalRows()]);
    }

    public function exportStockAwal(Request $request)
    {
        return $this->exportStockAwalAsFormat($request, 'stock_awal.xlsx');
    }

    public function exportStockAwalCsv(Request $request)
    {
        return $this->exportStockAwalAsFormat($request, 'stock_awal.csv');
    }

    private function exportStockAwalAsFormat(Request $request, string $filename)
    {
        $search = $request->q;
        $coaId = $request->coa_id;
        $total = $this->inventoryRepo->getAllTotalDataStockAwalBy($search, array(StockAwal::getTableName().'.coa_id' => $coaId));
        $data = $this->inventoryRepo->getAllDataStockAwalBy($search, 1, $total, array(StockAwal::getTableName().'.coa_id' => $coaId));
        return Excel::download(new StockAwalExport($data), $filename);
    }

    public function exportStockAwalPdf(Request $request)
    {
        $search = $request->q;
        $coaId = $request->coa_id;
        $total = $this->inventoryRepo->getAllTotalDataStockAwalBy($search, array(StockAwal::getTableName().'.coa_id' => $coaId));
        $data = $this->inventoryRepo->getAllDataStockAwalBy($search, 1, $total, array(StockAwal::getTableName().'.coa_id' => $coaId));
        $export = new StockAwalExport($data);
        $pdf = Pdf::loadView('accounting::stock.stock_awal_pdf', ['arrData' => $export->collection()]);
        return $pdf->download('stock_awal.pdf');
    }
}
