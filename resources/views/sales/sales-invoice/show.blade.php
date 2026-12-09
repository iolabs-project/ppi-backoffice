@extends('layouts.app')
@section('content')
    @php
        use App\Enums\SalesInvoiceStatus;
        $draft = SalesInvoiceStatus::DRAFT->value;
    @endphp
    <div x-data="detailPage()" class="order-page">
        <div class="order-hd order-hd--start">
            <div>
                <a href="{{ route('sales.sales_orders.index') }}" class="btn btn-ghost btn-sm" style="margin-bottom:10px;">
                    <x-misc.icon name="chev-left" :size="13" />Kembali
                </a>
                <div class="order-title-row">
                    <h1 class="order-title display">{{ $salesInvoice->number }}</h1>
                    <x-misc.status-badge :status="$salesInvoice->status" />
                </div>
                <div class="order-sub">
                    Dibuat {{ $salesInvoice->created_at->translatedFormat('d M Y') }} oleh <span
                        style="font-weight:600;">{{ $salesInvoice->creator->username }}</span>
                </div>
            </div>
            <div class="order-actions">

                {{-- TODO: Add edit button --}}
                
                @if (auth()->user()->can('sales.invoices.delete') && $salesInvoice->status === $draft)
                    <button class="btn btn-ghost" @click="handleCancel({{ $salesInvoice->id }})"><x-misc.icon name="x"
                            :size="14" />Batal Tagihan</button>
                @endif

                <a href="{{ route('sales.sales_invoices.print', $salesInvoice->id) }}" target="_blank" rel="noopener" class="btn btn-ghost">
                    <x-misc.icon name="print" :size="14" />Cetak
                </a>
            </div>
        </div>

        <div class="card order-meta">
            @foreach ([['Customer', $salesInvoice->customer->name, true], ['Tanggal Invoice', $salesInvoice->invoice_date->format('d/m/Y'), false], ['No. Referensi', $salesInvoice->reference_number ?: '-', false], ['Jatuh Tempo', $salesInvoice->due_date->format('d/m/Y'), false], ['Gudang', $salesInvoice->warehouse->name, false]] as [$lbl, $val, $av])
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
                            <th style="text-align:right;">Quantity</th>
                            <th>Satuan</th>
                            <th style="text-align:right;">Harga Jual</th>
                            <th style="text-align:right;">Diskon</th>
                            <th style="text-align:right;">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($salesInvoice->items as $i => $it)
                            <tr>
                                <td class="mono" style="color:var(--ink-4);">{{ str_pad($i + 1, 2, '0', STR_PAD_LEFT) }}</td>
                                <td>
                                    <div style="font-weight:600;">{{ $it->product->name }}</div>
                                    <div class="mono" style="font-size:11px; color:var(--ink-4);">{{ $it->product->code }}
                                    </div>
                                </td>
                                <td class="num" style="text-align:right;">{{ number_format($it->quantity, 2) }}
                                </td>
                                <td style="color:var(--ink-3);">{{ $it->product->unit->symbol }}</td>
                                <td class="num" style="text-align:right;">
                                    {{ number_format($it->unit_price * $it->quantity, 2) }}
                                    ({{ number_format($it->unit_price, 2) }})
                                </td>
                                <td class="num" style="text-align:right;">
                                    {{ number_format($it->discount_amount, 2) }}
                                    ({{ number_format($it->discount_percentage, 2) }}%)
                                </td>
                                <td class="num" style="text-align:right; font-weight:600;">
                                    {{ number_format($it->total_amount, 2) }}
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="2" style="text-align:center; font-weight:600;">Total</td>
    
                            <td class="num" style="text-align:right; font-weight:600;">
                                {{ number_format($salesInvoice->items->sum('quantity'), 2) }}</td>
                            <td>Unit</td>
                            <td class="num" style="text-align:right; font-weight:600;">
                                {{ number_format(
                                    $salesInvoice->items->sum(function ($item) {
                                        return $item->unit_price * $item->quantity;
                                    }),
                                    2,
                                    '.',
                                    ',',
                                ) }}
                            </td>
                            <td class="num" style="text-align:right; font-weight:600;">
                                {{ number_format($salesInvoice->items->sum('discount_amount'), 2) }}</td>
                            <td class="num" style="text-align:right; font-weight:600;">
                                {{ number_format($salesInvoice->items->sum('total_amount'), 2) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        @if (($salesInvoice->charges && $salesInvoice->charges->isNotEmpty()) || ($salesInvoice->costs && $salesInvoice->costs->isNotEmpty()))
            <div class="card" style="overflow:hidden;">
                @if ($salesInvoice->charges->isNotEmpty())
                    <div class="card-hd">
                        <div class="display card-hd-title">Biaya Tambahan (Tagih ke Customer)</div>
                    </div>
                    <div class="tbl-scroll">
                        <table class="tbl">
                            <thead>
                                <tr>
                                    <th style="width:48px;">#</th>
                                    <th>Deskripsi</th>
                                    <th>Akun</th>
                                    <th style="text-align:right;">Jumlah</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($salesInvoice->charges as $i => $charge)
                                    <tr>
                                        <td class="mono" style="color:var(--ink-4);">
                                            {{ str_pad($i + 1, 2, '0', STR_PAD_LEFT) }}</td>
                                        <td>{{ $charge->description ?: '—' }}</td>
                                        <td>{{ $charge->account ? $charge->account->code . ' - ' . $charge->account->name : '—' }}</td>
                                        <td class="num" style="text-align:right; font-weight:600;">
                                            {{ number_format($charge->amount, 2) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
    
                            <tfoot>
                                <tr>
                                    <td colspan="3" style="text-align:center; font-weight:600;">Total</td>
                                    <td class="num" style="text-align:right; font-weight:600;">
                                        {{ number_format($salesInvoice->charges->sum('amount'), 2) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif
            </div>
        @endif

        <div class="card" style="overflow:hidden;">
            <div class="order-items-split order-items-split--aside">
                <div class="order-notes">
                    <div class="label">Catatan Internal</div>
                    <div class="order-notes__text">{{ $salesInvoice->note }}</div>
                </div>
                <div class="order-detail-summary">
                    @foreach ([
                        {{-- Sales items only store total_amount (net of item discount), so add the discount back for the gross value --}}
                        ['Nilai Bruto',               $salesInvoice->items->sum(fn ($item) => $item->total_amount + $item->discount_amount), false, false],
                        ['Diskon Item',               -$salesInvoice->items->sum('discount_amount'),  false, false],
                        ['Subtotal',                  $salesInvoice->subtotal,                        false, true],
                        ['Diskon',                    -$salesInvoice->discount_amount,                false, false],
                        ['Pajak',                     $salesInvoice->tax_amount,                     false, false],
                        ['Biaya Tambahan (Customer)', $salesInvoice->charges->sum('amount'),          false, false],
                        ['Uang Muka',                 -$salesInvoice->down_payment_amount,            false, false],
                        ['Total',                     $salesInvoice->total_amount,                    true,  true],
                    ] as [$lbl, $val, $bold, $divider])
                        <div
                            style="display:flex; justify-content:space-between; padding:6px 0; font-size:{{ $bold ? 15 : 13 }}px; font-weight:{{ $bold ? 700 : 500 }}; {{ $divider ? 'border-top:1px solid var(--line-2); margin-top:8px; padding-top:12px;' : '' }}">
                            <span style="color:{{ $bold ? 'var(--ink)' : 'var(--ink-3)' }};">{{ $lbl }}</span>
                            <span class="num"
                                style="color:{{ $bold ? 'var(--accent-fg)' : 'var(--ink)' }};">{{ $val < 0 ? '-' : '' }}{{ number_format(abs($val), 2) }}</span>
                        </div>
                    @endforeach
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
                        title: 'Apakah Anda yakin ingin membatalkan Tagihan Penjualan ini?',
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
                                    'sales.sales_invoices.cancel', id));
                                Swal.close();
                                Toast.fire({
                                    icon: 'success',
                                    title: response.data.message
                                });
                                window.location.reload();
                            } catch (error) {
                                Swal.close();
                                let message = 'Terjadi kesalahan saat membatalkan Tagihan Penjualan. Silakan coba lagi.';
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

                async handleCreateDeliveryOrder(id) {
                    Swal.fire({
                        title: 'Apakah Anda yakin ingin membuat Pengiriman Barang untuk SO ini?',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Ya, buat',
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
                                    'sales.delivery_orders.store', {
                                        sales_order_id: id
                                    }));
                                Swal.close();
                                Toast.fire({
                                    icon: 'success',
                                    title: response.data.message
                                });

                                window.location.href = response.data.redirect;
                            } catch (error) {
                                Swal.close();
                                let title = 'Terjadi kesalahan yang tidak terduga. Silakan coba lagi.';
                                let html = null;
                                if (error.response?.status === 422) {
                                    title = 'Validasi gagal. Silakan periksa kembali input Anda.';
                                    html = '<ul style="text-align:left; margin:0; padding-left:20px;">' +
                                        Object.values(error.response.data.errors)
                                        .flat()
                                        .map(msg => `<li>${msg}</li>`)
                                        .join('') +
                                        '</ul>';
                                } else if (error.response?.data?.message) {
                                    title = error.response.data.message;
                                }
                                Toast.fire({
                                    icon: 'error',
                                    title: title,
                                    html: html
                                });
                            }

                        }
                    })
                },

                async handleCreateSalesInvoice(id) {
                    Swal.fire({
                        title: 'Apakah Anda yakin ingin membuat Tagihan untuk SO ini?',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Ya, buat',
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
                                    'sales.sales_invoices.store', {
                                        sales_order_id: id
                                    }));
                                Swal.close();
                                Toast.fire({
                                    icon: 'success',
                                    title: response.data.message
                                });

                                window.location.href = response.data.redirect;
                            } catch (error) {
                                Swal.close();
                                let message =
                                    'Terjadi kesalahan saat membuat Tagihan. Silakan coba lagi.';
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
                }
            };
        }
    </script>
@endpush
