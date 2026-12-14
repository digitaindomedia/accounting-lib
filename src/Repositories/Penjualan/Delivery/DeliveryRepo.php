<?php

namespace Icso\Accounting\Repositories\Penjualan\Delivery;

use Exception;
use Icso\Accounting\Enums\JurnalStatusEnum;
use Icso\Accounting\Enums\SettingEnum;
use Icso\Accounting\Enums\StatusEnum;
use Icso\Accounting\Enums\TypeEnum;
use Icso\Accounting\Models\Akuntansi\JurnalTransaksi;
use Icso\Accounting\Models\Penjualan\Invoicing\SalesInvoicingDelivery;
use Icso\Accounting\Models\Penjualan\Order\SalesOrder;
use Icso\Accounting\Models\Penjualan\Order\SalesOrderProduct;
use Icso\Accounting\Models\Penjualan\Pengiriman\SalesDelivery;
use Icso\Accounting\Models\Penjualan\Pengiriman\SalesDeliveryMeta;
use Icso\Accounting\Models\Penjualan\Pengiriman\SalesDeliveryProduct;
use Icso\Accounting\Models\Penjualan\Pengiriman\SalesDeliveryProductItem;
use Icso\Accounting\Models\Penjualan\Retur\SalesReturProduct;
use Icso\Accounting\Models\Persediaan\Inventory;
use Icso\Accounting\Repositories\Akuntansi\JurnalTransaksiRepo;
use Icso\Accounting\Repositories\ElequentRepository;
use Icso\Accounting\Repositories\Penjualan\Order\SalesOrderRepo;
use Icso\Accounting\Repositories\Persediaan\Inventory\Interface\InventoryRepo;
use Icso\Accounting\Repositories\Utils\SettingRepo;
use Icso\Accounting\Services\ActivityLogService;
use Icso\Accounting\Services\FileUploadService;
use Icso\Accounting\Services\IdentityStockService;
use Icso\Accounting\Services\AutoConsumeProductionService;
use Icso\Accounting\Utils\Helpers;
use Icso\Accounting\Utils\KeyNomor;
use Icso\Accounting\Utils\RequestAuditHelper;
use Icso\Accounting\Utils\TransactionsCode;
use Icso\Accounting\Utils\Utility;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DeliveryRepo extends ElequentRepository
{
    protected $model;
    protected ActivityLogService $activityLog;
    protected string $lastError = '';

    public function __construct(SalesDelivery $model, ?ActivityLogService $activityLog = null)
    {
        parent::__construct($model);
        $this->model = $model;
        $this->activityLog = $activityLog ?? app(ActivityLogService::class);
    }

    public function getLastError(): string
    {
        return $this->lastError;
    }

    // ... [Keep getAllDataBy, getAllTotalDataBy as original] ...
    public function getAllDataBy($search, $page, $perpage, array $where = [])
    {
        $model = new $this->model;
        return $model->when(!empty($where), function ($query) use($where){
            $query->where(function ($que) use($where){
                foreach ($where as $item){
                    $metod = $item['method'];
                    if($metod == 'whereBetween'){
                        $que->$metod($item['value']['field'], $item['value']['value']);
                    } else {
                        $que->$metod($item['value']);
                    }
                }
            });
        })->when(!empty($search), function ($query) use($search){
            // Keep every search alternative under the active delivery filters.
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('delivery_no', 'like', '%' .$search. '%')
                    ->orWhereHas('vendor', function ($vendorQuery) use($search) {
                        $vendorQuery->where('vendor_name', 'like', '%' .$search. '%')
                            ->orWhere('vendor_company_name', 'like', '%' .$search. '%');
                    })
                    ->orWhereHas('order', function ($orderQuery) use($search) {
                        $orderQuery->where('order_no', 'like', '%' .$search. '%');
                    });
            });
        })->orderBy('delivery_date','desc')
            ->with([
                'vendor',
                'order',
                'order.ordermeta',
                'warehouse',
                'deliveryproduct.product',
                'deliveryproduct.product.productconvertion',
                'deliveryproduct.product.productconvertion.unit',
                'deliveryproduct.product.productconvertion.base_unit',
                'deliveryproduct.items',
                'deliveryproduct.unit',
                'deliveryproduct.tax'
            ])
            ->offset($page)->limit($perpage)->get();
    }

    public function getAllTotalDataBy($search, array $where = [])
    {
        $model = new $this->model;
        return $model->when(!empty($where), function ($query) use($where){
            $query->where(function ($que) use($where){
                foreach ($where as $item){
                    $metod = $item['method'];
                    if($metod == 'whereBetween'){
                        $que->$metod($item['value']['field'], $item['value']['value']);
                    } else {
                        $que->$metod($item['value']);
                    }
                }
            });
        })->when(!empty($search), function ($query) use($search){
            // Use the same grouped conditions as the list query for pagination.
            $query->where(function ($searchQuery) use ($search) {
                $searchQuery->where('delivery_no', 'like', '%' .$search. '%')
                    ->orWhereHas('vendor', function ($vendorQuery) use($search) {
                        $vendorQuery->where('vendor_name', 'like', '%' .$search. '%')
                            ->orWhere('vendor_company_name', 'like', '%' .$search. '%');
                    })
                    ->orWhereHas('order', function ($orderQuery) use($search) {
                        $orderQuery->where('order_no', 'like', '%' .$search. '%');
                    });
            });
        })->orderBy('delivery_date','desc')->count();
    }

    /**
     * Store method with Strict Transaction
     */
    public function store(Request $request, array $other = [])
    {
        $this->lastError = '';
        $id = $request->id;
        $userId = $request->user_id;
        $oldData = null;
        if (!empty($id)) {
            $oldData = $this->findOne($id, [], ['order','order.ordermeta', 'vendor', 'warehouse','deliveryproduct','deliveryproduct.items','deliveryproduct.unit','deliveryproduct.product','deliveryproduct.orderproduct'])?->toArray();
        }

        // Prepare Data
        $data = $this->gatherHeaderData($request);

        DB::beginTransaction();
        try {
            if (!empty($id)) {
                $existingDelivery = SalesDelivery::lockForUpdate()->find($id);
                if (!$existingDelivery) {
                    throw new Exception('Data pengiriman tidak ditemukan.');
                }
                if ((int) $existingDelivery->order_id !== (int) $request->order_id) {
                    throw new Exception('Sales Order pada pengiriman yang sudah tersimpan tidak dapat diubah.');
                }
                if ($this->hasInvoiceDependency($id, $existingDelivery->order_id)) {
                    throw new Exception('Pengiriman tidak dapat diedit karena sudah invoice.');
                }
                if (SalesReturProduct::whereIn(
                    'delivery_product_id',
                    SalesDeliveryProduct::where('delivery_id', $id)->pluck('id')
                )->exists()) {
                    throw new Exception('Pengiriman tidak dapat diedit karena sudah memiliki retur.');
                }
            }

            // 1. Create/Update Header
            if (empty($id)) {
                $data['created_at'] = date('Y-m-d H:i:s');
                $data['created_by'] = $userId;
                $data['delivery_status'] = StatusEnum::OPEN;
                $res = $this->create($data);
                $deliveryId = $res->id;
            } else {
                $this->update($data, $id);
                $deliveryId = $id;
                $this->deleteAdditional($deliveryId);
            }

            $products = is_array($request->deliveryproduct)
                ? $request->deliveryproduct
                : json_decode(json_encode($request->deliveryproduct), true);

            $this->validateStockAvailability($products, (int) $request->warehouse_id, $data['delivery_date']);

            if(!empty($request->shipping_address)){
                SalesDeliveryMeta::create([
                    'delivery_id' => $deliveryId,
                    'meta_key' => 'shipping_address',
                    'meta_value' => $request->shipping_address
                ]);
            }

            // 2. Process Products
            $identityService = new IdentityStockService();

            if (!empty($products)) {
                foreach ($products as $itemRaw) {

                    $orderProductId = (int) ($itemRaw['order_product_id'] ?? 0);
                    $findProductOrder = SalesOrderProduct::with('product')
                        ->lockForUpdate()
                        ->find($orderProductId);

                    if (!$findProductOrder) {
                        throw new Exception(
                            "Baris order produk untuk pengiriman ini sudah tidak ditemukan. " .
                            "Data pengiriman tidak diubah."
                        );
                    }

                    if ((int) $findProductOrder->order_id !== (int) $request->order_id) {
                        throw new Exception('Produk pengiriman tidak berasal dari Sales Order yang dipilih.');
                    }

                    if ((int) ($itemRaw['product_id'] ?? 0) !== (int) $findProductOrder->product_id
                        || (int) ($itemRaw['unit_id'] ?? 0) !== (int) $findProductOrder->unit_id) {
                        throw new Exception('Produk atau satuan pengiriman tidak sesuai dengan Sales Order.');
                    }

                    $product     = $findProductOrder->product;
                    if (!$product) {
                        throw new Exception('Produk Sales Order tidak ditemukan.');
                    }
                    $sellPrice   = $findProductOrder->price;
                    $isIdentity  = $product && $product->usesIdentityTracking();

                    // Ambil identity items (support 2 payload)
                    $identityItems = $itemRaw['items']
                        ?? $itemRaw['orderproduct']['items']
                        ?? $itemRaw['deliveryproduct']['items'] ?? [];

                    /** ===== VALIDASI ===== */
                    if ($isIdentity && empty($identityItems)) {
                        throw new Exception(
                            "Produk {$product->item_name} wajib memilih {$product->identity_label}"
                        );
                    }

                    $qty = 0;
                    // Satu nilai identity (mis. "Batch A") dapat berasal dari
                    // beberapa baris penerimaan. Yang harus unik pada delivery
                    // adalah baris stok sumbernya, bukan nilai batch-nya.
                    $usedIdentityItemIds = [];

                    if ($isIdentity) {
                        foreach ($identityItems as $row) {

                            $identityValue = trim($row['identity_value'] ?? '');
                            $rowQty = (float) ($row['qty'] ?? 0);

                            if ($identityValue === '') {
                                throw new Exception("{$product->identity_label} tidak boleh kosong");
                            }

                            if ($rowQty <= 0) {
                                throw new Exception("Qty {$product->identity_label} harus > 0");
                            }

                            $identityItemId = (int) ($row['identity_item_id'] ?? 0);
                            if (in_array($identityItemId, $usedIdentityItemIds, true)) {
                                throw new Exception("Baris stok {$product->identity_label} dipilih lebih dari sekali");
                            }

                            $usedIdentityItemIds[] = $identityItemId;
                            $qty += $rowQty;
                        }
                    } else {
                        $qty = (float) ($itemRaw['qty'] ?? 0);
                    }

                    if ($qty <= 0) {
                        throw new Exception("Qty {$product->item_name} tidak valid");
                    }

                    $deliveredQty = (float) SalesDeliveryProduct::where('order_product_id', $orderProductId)
                        ->lockForUpdate()
                        ->sum('qty');
                    $remainingQty = max((float) $findProductOrder->qty - $deliveredQty, 0);
                    if (($qty - $remainingQty) > 0.000001) {
                        throw new Exception(
                            "Qty {$product->item_name} melebihi sisa Sales Order ({$remainingQty})."
                        );
                    }

                    $subtotal = Helpers::hitungSubtotal(
                        $qty,
                        $sellPrice,
                        $findProductOrder->discount,
                        $findProductOrder->discount_type
                    );

                    $deliveryProduct = SalesDeliveryProduct::create([
                        'delivery_id'       => $deliveryId,
                        'qty'               => $qty,
                        'qty_left'          => $qty,
                        'product_id'        => $findProductOrder->product_id,
                        'unit_id'           => $findProductOrder->unit_id,
                        'order_product_id'  => $orderProductId,
                        'multi_unit'        => 0,
                        'hpp_price'         => 0,
                        'sell_price'        => $sellPrice,
                        'tax_id'            => $findProductOrder->tax_id,
                        'tax_percentage'    => $findProductOrder->tax_percentage,
                        'discount'          => $findProductOrder->discount,
                        'subtotal'          => $subtotal,
                        'tax_type'          => $findProductOrder->tax_type,
                        'discount_type'     => $findProductOrder->discount_type,
                    ]);

                    if ($isIdentity) {
                        foreach ($identityItems as $row) {

                            SalesDeliveryProductItem::create([
                                'delivery_product_id' => $deliveryProduct->id,
                                'product_id'        => $itemRaw['product_id'],
                                'identity_item_id'    => (int) $row['identity_item_id'],
                                'identity_value'      => $row['identity_value'],
                                'qty'                 => (float) $row['qty']
                            ]);
                        }
                        $identityService->consume(
                            collect($identityItems)->map(fn ($row) => [
                                'identity_item_id' => (int) $row['identity_item_id'],
                                'qty'              => (float) $row['qty'],
                            ])->toArray()
                        );
                    }
                }
            }

            $this->handleAutoConsumeForDelivery($deliveryId);

            // 3. Posting Jurnal (CRITICAL)
            // This calculates HPP, logs inventory, and creates Journals.
            // Throws Exception if unbalanced.
            $this->postingJurnal($deliveryId);

            // 4. Update Order Status
            SalesOrderRepo::changeStatusByDelivery($request->order_id);

            // 5. File Upload
            $this->handleFileUploads($request->file('files'), $deliveryId, $userId);

            DB::commit();

            $this->activityLog->log([
                'user_id' => $userId,
                'action' => empty($id)
                    ? 'Tambah data pengiriman penjualan dengan nomor ' . $data['delivery_no']
                    : 'Edit data pengiriman penjualan dengan nomor ' . $data['delivery_no'],
                'model_type' => SalesDelivery::class,
                'model_id' => $deliveryId,
                'old_values' => $oldData,
                'new_values' => $this->findOne($deliveryId, [], ['order','order.ordermeta', 'vendor', 'warehouse','deliveryproduct','deliveryproduct.items','deliveryproduct.unit','deliveryproduct.product','deliveryproduct.orderproduct'])?->toArray(),
                'request_payload' => RequestAuditHelper::sanitize($request),
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

            return true;

        } catch (Exception $e) {
            DB::rollBack();
            $this->lastError = $e->getMessage();
            Log::error("[DeliveryRepo][store] " . $e->getMessage());
            return false;
        }
    }

    private function validateStockAvailability(?array $products, int $warehouseId, string $deliveryDate): void
    {
        if (!$this->isStockMinusDisallowed() || empty($products)) {
            return;
        }

        $inventoryRepo = new InventoryRepo(new Inventory());
        $stockRequests = [];

        foreach ($products as $itemRaw) {
            $orderProductId = $itemRaw['order_product_id'] ?? null;
            $findProductOrder = $orderProductId
                ? SalesOrderProduct::with('product')->find($orderProductId)
                : null;

            if (!$findProductOrder || !$findProductOrder->product) {
                continue;
            }

            $product = $findProductOrder->product;
            $productId = (int) ($itemRaw['product_id'] ?? $findProductOrder->product_id);
            $unitId = (int) ($itemRaw['unit_id'] ?? $findProductOrder->unit_id);
            $qty = $this->resolveRequestedQty($itemRaw, $product);

            if ($qty <= 0) {
                continue;
            }

            $factor = $inventoryRepo->getConversionFactorToSmallest($productId, $unitId);
            $key = $productId . ':' . $warehouseId;

            if (!isset($stockRequests[$key])) {
                $stockRequests[$key] = [
                    'product_id' => $productId,
                    'warehouse_id' => $warehouseId,
                    'product_name' => $product->item_name ?? ('Produk #' . $productId),
                    'requested_qty' => 0,
                ];
            }

            $stockRequests[$key]['requested_qty'] += $qty * $factor;
        }

        foreach ($stockRequests as $request) {
            $availableQty = (float) Inventory::where('product_id', $request['product_id'])
                ->where('warehouse_id', $request['warehouse_id'])
                ->where('inventory_date', '<=', $deliveryDate)
                ->sum(DB::raw('qty_in - qty_out'));

            if ($availableQty < (float) $request['requested_qty']) {
                throw new Exception(
                    "Stok {$request['product_name']} tidak mencukupi. Stok tersedia: " .
                    number_format($availableQty, 2, ',', '.') .
                    ", qty pengiriman: " .
                    number_format((float) $request['requested_qty'], 2, ',', '.')
                );
            }
        }
    }

    private function isStockMinusDisallowed(): bool
    {
        $settingKeys = [
            SettingEnum::STOCK_MINUS,
            SettingEnum::STOK_TIDAK_BOLEH_MINUS,
            'stok_tidak_boleh_minus',
            'stok_tidak_boleh_kurang',
            'stock_not_allowed_minus',
        ];

        $value = '';
        foreach ($settingKeys as $settingKey) {
            $value = SettingRepo::getOptionValue($settingKey);
            if ($value !== '') {
                break;
            }
        }

        return in_array(strtolower((string) $value), ['1', 'true', 'yes', 'on'], true);
    }

    private function resolveRequestedQty(array $itemRaw, $product): float
    {
        if ($product && $product->usesIdentityTracking()) {
            $identityItems = $itemRaw['items']
                ?? $itemRaw['orderproduct']['items']
                ?? $itemRaw['deliveryproduct']['items'] ?? [];

            return array_reduce($identityItems, function ($total, $row) {
                return $total + (float) ($row['qty'] ?? 0);
            }, 0.0);
        }

        return (float) ($itemRaw['qty'] ?? 0);
    }

    private function gatherHeaderData(Request $request)
    {
        $deliveryNo = $request->delivery_no ?: self::generateCodeTransaction(new SalesDelivery(), KeyNomor::NO_DELIVERY_ORDER, 'delivery_no', 'delivery_date');

        return [
            'delivery_no'   => $deliveryNo,
            'delivery_date' => !empty($request->delivery_date) ? Utility::changeDateFormat($request->delivery_date) : date('Y-m-d'),
            'order_id'      => $request->order_id,
            'vendor_id'     => $request->vendor_id,
            'warehouse_id'  => $request->warehouse_id,
            'note'          => $request->note,
            'updated_at'    => date('Y-m-d H:i:s'),
            'updated_by'    => $request->user_id,
        ];
    }

    public function deleteAdditional($id)
    {
        $identityService = new IdentityStockService();
        $deliveryProducts = SalesDeliveryProduct::with('items')
            ->where('delivery_id', $id)
            ->get();

        $itemsToRestore = [];
        foreach ($deliveryProducts as $deliveryProduct) {
            foreach ($deliveryProduct->items as $row) {
                $identityItemId = (int) ($row->identity_item_id ?? 0);
                $qty = (float) ($row->qty ?? 0);
                if ($identityItemId > 0 && $qty > 0) {
                    $itemsToRestore[] = [
                        'identity_item_id' => $identityItemId,
                        'qty' => $qty,
                    ];
                }
            }
        }

        if (!empty($itemsToRestore)) {
            $identityService->restore($itemsToRestore);
        }

        (new AutoConsumeProductionService())->deleteBySource('sales_delivery_auto', (int) $id);
        InventoryRepo::deleteInventory(TransactionsCode::DELIVERY_ORDER, $id);
        JurnalTransaksiRepo::deleteJurnalTransaksi(TransactionsCode::DELIVERY_ORDER, $id);
        SalesDeliveryProductItem::whereIn('delivery_product_id', $deliveryProducts->pluck('id')->toArray())->delete();
        SalesDeliveryProduct::where('delivery_id', $id)->delete();
        SalesDeliveryMeta::where('delivery_id', $id)->delete();
    }

    public function destroy(int $id, int $userId): bool
    {
        $this->lastError = '';
        DB::beginTransaction();
        try {
            // Lock the delivery before checking dependencies. This keeps invoice
            // creation and delivery deletion from passing their checks concurrently.
            $delivery = SalesDelivery::with([
                'order',
                'order.ordermeta',
                'vendor',
                'warehouse',
                'deliveryproduct',
                'deliveryproduct.items',
                'deliveryproduct.unit',
                'deliveryproduct.product',
                'deliveryproduct.orderproduct',
            ])->lockForUpdate()->find($id);

            if (!$delivery) {
                throw new Exception('Data pengiriman tidak ditemukan.');
            }

            if ($this->hasInvoiceDependency($id, $delivery->order_id)) {
                throw new Exception('Pengiriman tidak dapat dihapus karena sudah invoice.');
            }

            $deliveryProductIds = $delivery->deliveryproduct->pluck('id');
            if (SalesReturProduct::whereIn('delivery_product_id', $deliveryProductIds)->exists()) {
                throw new Exception('Pengiriman tidak dapat dihapus karena sudah memiliki retur.');
            }

            $oldData = $delivery->toArray();
            $orderId = $delivery->order_id ?? null;

            $this->deleteAdditional($id);
            parent::delete($id);
            $this->resetSalesOrderStatus($orderId);
            DB::commit();

            $deliveryNo = $oldData['delivery_no'] ?? '';
            $this->activityLog->log([
                'user_id' => $userId,
                'action' => 'Hapus data pengiriman penjualan dengan nomor ' . $deliveryNo,
                'model_type' => SalesDelivery::class,
                'model_id' => $id,
                'old_values' => $oldData,
                'new_values' => null,
                'request_payload' => RequestAuditHelper::sanitize(request()),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return true;
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->lastError = $e->getMessage();
            Log::error('[DeliveryRepo][destroy] ' . $e->getMessage());
            return false;
        }
    }

    /**
     * An invoice dependency may be represented by the pivot row, or by the
     * sales order status for legacy/previously-created invoices.
     */
    private function hasInvoiceDependency(int $deliveryId, ?int $orderId = null): bool
    {
        if (SalesInvoicingDelivery::where('delivery_id', $deliveryId)->exists()) {
            return true;
        }

        return $orderId !== null && SalesOrder::whereKey($orderId)
            ->where('order_status', StatusEnum::INVOICE)
            ->exists();
    }

    /**
     * Refactored Posting Jurnal with Balance Check
     */
    public function postingJurnal($id, bool $skipInventoryLog = false, bool $preferExistingInventoryHpp = false)
    {
        // 1. Eager Load
        $find = $this->model->with(['deliveryproduct.product'])->find($id);

        if (!$find) return;

        // 2. Settings
        $coaSediaanDalamPerjalanan = SettingRepo::getOptionValue(SettingEnum::COA_SEDIAAN_DALAM_PERJALANAN);
        $coaSediaanDefault         = SettingRepo::getOptionValue(SettingEnum::COA_SEDIAAN);

        $inventoryRepo = new InventoryRepo(new Inventory());
        $journalEntries = [];
        $totalHppAll = 0;

        $note = !empty($find->note) ? $find->note : 'Pengiriman Barang';

        // 3. Process Products: Inventory Log + HPP Calculation
        foreach ($find->deliveryproduct as $item) {
            // Get Product COA
            $coaSediaan = $item->product->coa_id ?? $coaSediaanDefault;
            $productName = $item->product->item_name ?? '';

            // Calculate HPP (Moving Average)
            // Note: This must handle the logic: Cost of goods LEAVING warehouse
            $cost = $inventoryRepo->resolveOutgoingCost($item->product_id, $item->unit_id, $item->qty, $find->delivery_date);
            $hpp = $cost['hpp_smallest'];
            $hppUnit = $cost['hpp_unit'];
            $subtotalHpp = $cost['subtotal_hpp'];
            if ($preferExistingInventoryHpp) {
                $invLog = Inventory::where([
                    'transaction_code' => TransactionsCode::DELIVERY_ORDER,
                    'transaction_sub_id' => $item->id
                ])->first();
                if ($invLog) {
                    $hpp = (float) $invLog->nominal;
                    $hppUnit = $hpp * $cost['factor'];
                    $subtotalHpp = (float) $invLog->total_out;
                    if ($subtotalHpp <= 0) {
                        $subtotalHpp = $hpp * $cost['qty_smallest'];
                    }
                }
            }
            $totalHppAll += $subtotalHpp;

            if (!$skipInventoryLog) {
                // A. Log Inventory Transaction (Outgoing)
                $reqInventory = new Request();
                $reqInventory->coa_id = $coaSediaan;
                $reqInventory->user_id = $find->created_by;
                $reqInventory->inventory_date = $find->delivery_date;
                $reqInventory->transaction_code = TransactionsCode::DELIVERY_ORDER;
                $reqInventory->transaction_id = $find->id;
                $reqInventory->transaction_sub_id = $item->id;
                $reqInventory->qty_out = $item->qty;
                $reqInventory->warehouse_id = $find->warehouse_id;
                $reqInventory->product_id = $item->product_id;
                $reqInventory->price = $hppUnit; // Store will normalize this to the smallest unit.
                $reqInventory->note = $find->note;
                $reqInventory->unit_id = $item->unit_id;

                $inventoryRepo->store($reqInventory);
            }

            // B. Prepare Credit Entry (Reduce Inventory Asset)
            // We credit the specific Product Inventory Account
            $journalEntries[] = [
                'coa_id' => $coaSediaan,
                'posisi' => 'kredit',
                'nominal'=> $subtotalHpp,
                'sub_id' => $item->id,
                'note'   => $note . ' (' . $productName . ')'
            ];
        }

        // 4. Prepare Debit Entry (Inventory In Transit / COGS)
        // Usually Delivery Note moves stock to "In Transit" or directly to COGS depending on Incoterms.
        // Assuming Logic: Debit Sediaan Dalam Perjalanan
        if ($totalHppAll > 0) {
            $journalEntries[] = [
                'coa_id' => $coaSediaanDalamPerjalanan,
                'posisi' => 'debet',
                'nominal'=> $totalHppAll,
                'sub_id' => 0,
                'note'   => $note
            ];
        }

        // 5. Validate & Save Journal
        $this->validateAndSaveJournal($journalEntries, $find);
    }

    private function handleAutoConsumeForDelivery(int $deliveryId): void
    {
        $delivery = $this->model->with(['deliveryproduct'])->find($deliveryId);
        if (empty($delivery) || $delivery->deliveryproduct->isEmpty()) {
            return;
        }

        $items = [];
        foreach ($delivery->deliveryproduct as $item) {
            if (empty($item->product_id) || empty($item->unit_id) || (float) $item->qty <= 0) {
                continue;
            }

            $items[] = [
                'product_id' => (int) $item->product_id,
                'unit_id' => (int) $item->unit_id,
                'qty' => (float) $item->qty,
            ];
        }

        if (empty($items)) {
            return;
        }

        (new AutoConsumeProductionService())->createFromSalesItems($items, [
            'trigger' => 'delivery',
            'source_type' => 'sales_delivery_auto',
            'source_id' => (int) $delivery->id,
            'transaction_date' => $delivery->delivery_date,
            'warehouse_id' => (int) $delivery->warehouse_id,
            'user_id' => (int) $delivery->created_by,
            'note' => $delivery->note ?: 'Auto consume delivery ' . $delivery->delivery_no,
        ]);
    }

    private function validateAndSaveJournal(array $entries, $deliveryModel)
    {
        $totalDebit = 0;
        $totalCredit = 0;

        foreach ($entries as $e) {
            if ($e['posisi'] == 'debet') $totalDebit += $e['nominal'];
            else $totalCredit += $e['nominal'];
        }

        // Tolerance 1 Rupiah
        if (abs($totalDebit - $totalCredit) > 1) {
            throw new Exception("Jurnal Delivery {$deliveryModel->delivery_no} Tidak Balance! Debet: " . number_format($totalDebit) . ", Kredit: " . number_format($totalCredit));
        }

        $jurnalRepo = new JurnalTransaksiRepo(new JurnalTransaksi());

        foreach ($entries as $e) {
            if ($e['nominal'] == 0) continue;

            $jurnalRepo->create([
                'transaction_date'      => $deliveryModel->delivery_date,
                'transaction_datetime'  => $deliveryModel->delivery_date . " " . date('H:i:s'),
                'created_by'            => $deliveryModel->created_by,
                'updated_by'            => $deliveryModel->created_by,
                'transaction_code'      => TransactionsCode::DELIVERY_ORDER,
                'coa_id'                => $e['coa_id'],
                'transaction_id'        => $deliveryModel->id,
                'transaction_sub_id'    => $e['sub_id'],
                'transaction_no'        => $deliveryModel->delivery_no,
                'transaction_status'    => JurnalStatusEnum::OK,
                'debet'                 => ($e['posisi'] == 'debet') ? $e['nominal'] : 0,
                'kredit'                => ($e['posisi'] == 'kredit') ? $e['nominal'] : 0,
                'note'                  => $e['note'],
                'created_at'            => date("Y-m-d H:i:s"),
                'updated_at'            => date("Y-m-d H:i:s"),
            ]);
        }
    }

    private function handleFileUploads($uploadedFiles, $deliveryId, $userId)
    {
        if (!empty($uploadedFiles)) {
            $fileUpload = new FileUploadService();
            foreach ($uploadedFiles as $file) {
                $resUpload = $fileUpload->upload($file, tenant(), $userId);
                if ($resUpload) {
                    SalesDeliveryMeta::create([
                        'delivery_id' => $deliveryId,
                        'meta_key' => 'upload',
                        'meta_value' => $resUpload
                    ]);
                }
            }
        }
    }

    // ... [Keep getDeliveredProduct, getValueSediaanDalamPerjalan, getTotalDelivery, getQtyRetur, changeStatusDelivery as original] ...

    public function getDeliveredProduct($deliveryId,$idProduct,$idUnit)
    {
        return SalesDeliveryProduct::where(['product_id' => $idProduct, 'unit_id' => $idUnit, 'delivery_id' => $deliveryId])->sum('qty');
    }

    public static function getValueSediaanDalamPerjalan($idDelivery, $coaSediaanDalamPerjalananId)
    {
        $find = JurnalTransaksi::where(['transaction_code' => TransactionsCode::DELIVERY_ORDER, 'coa_id' => $coaSediaanDalamPerjalananId, 'transaction_id' => $idDelivery])->first();
        if($find){
            return $find->debet;
        } else {
            // Fallback to Inventory calculation if journal missing (should generally not happen with new atomic logic)
            return Inventory::where(['transaction_code' => TransactionsCode::DELIVERY_ORDER, 'transaction_id' => $idDelivery])->sum('total_out');
        }
    }

    public function getTotalDelivery($id)
    {
        $find = $this->findOne($id,array(),['deliveryproduct']);
        $total = 0;
        if($find && $find->deliveryproduct){
            foreach ($find->deliveryproduct as $item){
                $price = $item->sell_price;
                $subtotal = $item->qty * $price;
                $discount = 0;
                if(!empty($item->discount)){
                    if($item->discount_type == TypeEnum::DISCOUNT_TYPE_PERCENT){
                        $discount = ($item->discount / 100) * $subtotal;
                    } else {
                        $discount = $item->discount;
                    }
                }
                $total += ($subtotal - $discount);
            }
        }
        return $total;
    }

    public function getQtyRetur($delProductId)
    {
        return SalesReturProduct::where('delivery_product_id', $delProductId)->sum('qty');
    }

    public static function changeStatusDelivery($idDelivery, $statusDelivery=StatusEnum::SELESAI)
    {
        $instance = new self(new SalesDelivery(), app(ActivityLogService::class));
        $instance->update(['delivery_status' => $statusDelivery], $idDelivery);
    }

    public function resetSalesOrderStatus($orderId)
    {
        if (!empty($orderId)) {
            $count = SalesDelivery::where('order_id', $orderId)->count();
            if ($count == 0) {
                SalesOrderRepo::changeStatusOrderById($orderId, StatusEnum::OPEN);
            } else {
                SalesOrderRepo::changeStatusByDelivery($orderId);
            }
        }
    }
}
