@extends('layouts.app')
@section('content')
    @php
        use App\Enums\GoodsReceiptStatus;
        $draft = GoodsReceiptStatus::DRAFT->value;
        $finished = GoodsReceiptStatus::FINISHED->value;
    @endphp
    <div x-data="detailPage()" class="order-page">
        <div class="order-hd order-hd--start">
            <div>
                <a href="{{ route('purchasings.goods_receipts.index') }}" class="btn btn-ghost btn-sm"
                    style="margin-bottom:10px;">
                    <x-misc.icon name="chev-left" :size="13" />Kembali
                </a>
                <div class="order-title-row">
                    <h1 class="order-title display">{{ $goodsReceipt->number }}</h1>
                    <x-misc.status-badge :status="$goodsReceipt->status" />
                </div>
                <div class="order-sub">
                    Dibuat {{ $goodsReceipt->created_at->translatedFormat('d M Y') }} oleh <span
                        style="font-weight:600;">{{ $goodsReceipt->creator->username }}</span>
                </div>
            </div>
            <div class="order-actions">

                {{-- TODO: Add edit button --}}
                
                @if (auth()->user()->can('purchasing.goods-receipts.delete') && ($goodsReceipt->status == $draft || ($goodsReceipt->status == $finished && auth()->user()->hasRole(\App\Enums\RoleEnum::SUPER_ADMIN->value))))
                    <button class="btn btn-ghost" @click="handleCancel({{ $goodsReceipt->id }})"><x-misc.icon name="x"
                            :size="14" />Batal Penerimaan</button>
                @endif
                <a href="{{ route('purchasings.goods_receipts.print', $goodsReceipt->id) }}" target="_blank" rel="noopener" class="btn btn-ghost">
                    <x-misc.icon name="print" :size="14" />Cetak
                </a>

            </div>
        </div>

        <div class="card order-meta">
            @foreach ([['Vendor', $goodsReceipt->supplier->name, true], ['Nomor PO', $goodsReceipt->purchaseOrder->number, false], ['Tanggal Penerimaan', $goodsReceipt->receipt_date->format('d/m/Y'), false], ['No. Referensi', $goodsReceipt->reference_number ?: '-', false], ['Nomor Transportasi', $goodsReceipt->transportation_number ?? '-', false], ['Gudang Tujuan', $goodsReceipt->warehouse->name, false]] as [$lbl, $val, $av])
                <div>
                    <div class="label order-meta__label">{{ $lbl }}</div>
                    <div class="order-meta__value">
                        @if ($av)
                            <x-misc.avatar :name="$val" />
                        @endif
                        <span>{{ $val }}</span>
                    </div>
                </div>
            @endforeach
        </div>

        <div class="card" style="overflow:hidden;">
            <div class="card-hd">
                <div class="display card-hd-title">Daftar Produk</div>
            </div>
            <div class="tbl-scroll">
                <table class="tbl">
                    <thead>
                        <tr>
                            <th style="width:48px;">#</th>
                            <th>Produk</th>
                            <th>Batch</th>
                            <th style="text-align:right;">Quantity (Diharapkan)</th>
                            <th style="text-align:right;">Quantity (Diterima)</th>
                            <th style="text-align:right;">Quantity (Susut)</th>
                            <th>Satuan</th>
                            <th style="text-align:right;">Harga Beli</th>
                            <th style="text-align:right;">Diskon (%)</th>
                            <th style="text-align:right;">HPP</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($goodsReceipt->items as $i => $it)
                            <tr>
                                <td class="mono" style="color:var(--ink-4);">{{ str_pad($i + 1, 2, '0', STR_PAD_LEFT) }}</td>
                                <td>
                                    <div style="font-weight:600;">{{ $it->product->name }}</div>
                                    <div class="mono" style="font-size:11px; color:var(--ink-4);">{{ $it->product->code }}
                                    </div>
                                </td>
                                <td>
                                    <div style="font-weight:600;">{{ $it->batch_number }}</div>
                                </td>
                                <td class="num" style="text-align:right;">
                                    {{ number_format($it->expected_quantity, 2) }}</td>
                                <td class="num" style="text-align:right;">
                                    {{ number_format($it->received_quantity, 2) }}</td>
                                <td class="num" style="text-align:right;">
                                    {{ number_format($it->shrinkage_quantity, 2) }}</td>
                                <td style="color:var(--ink-3);">{{ $it->product->unit->symbol }}</td>
                                <td class="num" style="text-align:right;">{{ number_format($it->unit_price, 2) }}
                                </td>
                                <td class="num" style="text-align:right;">
                                    {{ number_format($it->discount_percentage, 2) }}</td>
                                <td class="num" style="text-align:right; font-weight:600;">
                                    {{ number_format($it->unit_cost, 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3" style="text-align:center; font-weight:600;">Total</td>
                            <td class="num" style="text-align:right; font-weight:600;">
                                {{ number_format($goodsReceipt->items->sum('expected_quantity'), 2) }}</td>
                            <td class="num" style="text-align:right; font-weight:600;">
                                {{ number_format($goodsReceipt->items->sum('received_quantity'), 2) }}</td>
                            <td class="num" style="text-align:right; font-weight:600;">
                                {{ number_format($goodsReceipt->items->sum('shrinkage_quantity'), 2) }}</td>
                            <td>Unit</td>
                            <td></td>
                            <td></td>
                            <td class="num" style="text-align:right; font-weight:600;">
                                {{ number_format($goodsReceipt->items->sum('unit_cost'), 2) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        @php
            $inventoryCostTotal = $goodsReceipt->costs->where('is_inventory_cost', true)->sum('amount');
            $nonInventoryCostTotal = $goodsReceipt->costs->where('is_inventory_cost', false)->sum('amount');
        @endphp
        @if ($goodsReceipt->costs->isNotEmpty())
            <div class="card" style="overflow:hidden;">
                <div class="card-hd">
                    <div class="display card-hd-title">Biaya Tambahan (Landed Cost)</div>
                </div>
                <div class="tbl-scroll">
                    <table class="tbl">
                        <thead>
                            <tr>
                                <th style="width:48px;">#</th>
                                <th>Deskripsi</th>
                                <th>Akun</th>
                                <th style="text-align:center;">Biaya Inventory</th>
                                <th style="text-align:right;">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($goodsReceipt->costs as $i => $cost)
                                <tr>
                                    <td class="mono" style="color:var(--ink-4);">{{ str_pad($i + 1, 2, '0', STR_PAD_LEFT) }}
                                    </td>
                                    <td>{{ $cost->description ?: '—' }}</td>
                                    <td>{{ $cost->account ? $cost->account->code . ' - ' . $cost->account->name : '—' }}</td>
                                    <td style="text-align:center;">{{ $cost->is_inventory_cost ? 'Ya' : 'Tidak' }}</td>
                                    <td class="num" style="text-align:right; font-weight:600;">
                                        {{ number_format($cost->amount, 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="4" style="text-align:center; font-weight:600;">Total Biaya Tambahan</td>
                                <td class="num" style="text-align:right; font-weight:600;">
                                    {{ number_format($goodsReceipt->costs->sum('amount'), 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>
        @endif

        <div class="card" style="overflow:hidden;">
            <div class="order-items-split order-items-split--aside-wide">
                <div class="order-notes">
                    <div class="label">Catatan Penerimaan</div>
                    <div class="order-notes__text">{{ $goodsReceipt->note }}</div>
                </div>
                <div class="order-detail-summary">
                    @foreach ([['Diskon', -$goodsReceipt->discount_amount, false], ['Biaya Tambahan (Inventory)', $inventoryCostTotal, false], ['Biaya Tambahan (Non-Inventory)', $nonInventoryCostTotal, false]] as [$lbl, $val, $bold])
                        <div
                            style="display:flex; justify-content:space-between; padding:6px 0; font-size:{{ $bold ? 15 : 13 }}px; font-weight:{{ $bold ? 700 : 500 }}; {{ $bold ? 'border-top:1px solid var(--line-2); margin-top:8px; padding-top:12px;' : '' }}">
                            <span style="color:{{ $bold ? 'var(--ink)' : 'var(--ink-3)' }};">{{ $lbl }}</span>
                            <span class="num"
                                style="color:{{ $bold ? 'var(--accent-fg)' : 'var(--ink)' }};">{{ $val < 0 ? '–' : '' }}{{ number_format(abs($val), 2) }}</span>
                        </div>
                    @endforeach
                    {{-- TODO: Add profit margin calculation --}}
                </div>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        function detailPage() {
            return {
                async handleCancel(id) {
                    Swal.fire({
                        title: 'Apakah Anda yakin ingin membatalkan Penerimaan Barang ini?',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Ya, batalkan',
                        cancelButtonText: 'Batal',
                        reverseButtons: true,
                    }).then(async (result) => {
                        if (result.isConfirmed) {
                            Swal.fire({
                                title: 'Memproses...',
                                allowOutsideClick: false,
                                didOpen: () => {
                                    Swal.showLoading();
                                }
                            });
                            try {
                                const response = await axios.post(route(
                                    'purchasings.goods_receipts.cancel', id));
                                Swal.close();
                                Toast.fire({
                                    icon: 'success',
                                    title: response.data.message
                                });
                                window.location.reload();
                            } catch (error) {
                                Swal.close();
                                let message =
                                    'Terjadi kesalahan saat membatalkan Penerimaan Barang. Silakan coba lagi.';
                                if (error.response?.data?.message) {
                                    message = error.response.data.message;
                                }
                                Toast.fire({
                                    icon: 'error',
                                    title: message
                                });
                            }

                        }
                    })
                },
            };
        }
    </script>
@endpush
