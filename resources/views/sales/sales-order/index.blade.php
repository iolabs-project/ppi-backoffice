@extends('layouts.app')
@section('content')
    @php
        use App\Enums\SalesOrderStatus;
        $draft = SalesOrderStatus::DRAFT->value;
        $open = SalesOrderStatus::OPEN->value;
        $cancelled = SalesOrderStatus::CANCELLED->value;
    @endphp
    <div x-data="datatable()" x-init="fetchData()" class="order-page">
        <div class="order-hd">
            <div>
                <h1 class="order-title display">Pemesanan Penjualan</h1>
                <div class="order-sub"><span x-text="tableData ? tableData.total : 0"></span> dokumen</div>
            </div>
            <div class="order-actions">
                <button class="btn btn-ghost" type="button" @click="exportXlsx()"><x-misc.icon name="download" :size="14" />Ekspor</button>
                @if (auth()->user()->can('sales.sales-orders.create'))
                    <a href="{{ route('sales.sales_orders.create') }}" class="btn btn-primary"><x-misc.icon name="plus"
                        :size="15" />Tambah</a>
                @endif
            </div>
        </div>

        <div class="filter-pills">
            @foreach ($status as $s)
                <button x-on:click="setStatus('{{ $s['id'] }}')"
                    :class="filter === '{{ $s['id'] }}' ? 'filter-pill filter-pill--active' : 'filter-pill'">
                    <span x-text="'{{ $s['name'] }}'"></span>
                </button>
            @endforeach
        </div>

        <div class="table-toolbar">
            <div class="table-search">
                <span class="table-search__icon"><x-misc.icon name="search" :size="14" /></span>
                <input class="table-search__input" placeholder="Cari nomor SO / customer / PO..."
                    x-model="search" x-on:input.debounce.400ms="page = 1; fetchData()" />
            </div>
            <div class="table-toolbar__spacer"></div>
            <button class="table-filter-btn" :class="showFilters && 'table-filter-btn--active'"
                @click="showFilters = !showFilters">
                <x-misc.icon name="filter" :size="13" />Filter
            </button>
        </div>

        <div class="filter-panel" x-show="showFilters" x-cloak>
            <div class="filter-panel__group">
                <label class="filter-panel__label">Dari Tanggal</label>
                <input type="date" class="filter-panel__input" x-model="dateFrom"
                    x-on:change="page = 1; fetchData()" />
            </div>
            <div class="filter-panel__group">
                <label class="filter-panel__label">Sampai Tanggal</label>
                <input type="date" class="filter-panel__input" x-model="dateTo"
                    x-on:change="page = 1; fetchData()" />
            </div>
            <button class="filter-panel__reset" @click="dateFrom = ''; dateTo = ''; page = 1; fetchData()">
                <x-misc.icon name="x" :size="12" />Reset
            </button>
        </div>

        <div class="card table-card">
            <div class="tbl-scroll">
                <table class="tbl">
                    <thead>
                        <tr>
                            <th>Nomor SO</th>
                            <th>PO Terkait</th>
                            <th>Tanggal</th>
                            <th>Customer</th>
                            <th>Gudang</th>
                            <th>Jatuh Tempo</th>
                            <th>Dikirim</th>
                            <th>Tagihan</th>
                            <th style="text-align:right;">Total</th>
                            <th>Status</th>
                            <th style="width:40px;"></th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-if="loading">
                            <tr>
                                <td colspan="11" style="text-align:center; color:var(--ink-3); padding:20px;">
                                    Memuat data...
                                </td>
                            </tr>
                        </template>
    
                        <template x-if="!loading && tableData.data.length === 0">
                            <tr>
                                <td colspan="11" style="text-align:center; color:var(--ink-3); padding:20px;">
                                    Tidak ada data
                                </td>
                            </tr>
                        </template>
    
                        <template x-if="!loading">
                            <template x-for="row in tableData.data" :key="row.id">
                                <tr class="row-tap" x-show="filter === 'all' || filter === row.status"
                                    @click="window.location = route('sales.sales_orders.show', row.id)">
                                    <td class="mono" style="font-weight:600;" x-text="row.number"></td>
                                    <td>
                                        <template x-if="row.purchase_orders?.length">
                                            <span class="chip chip-ok"
                                                :title="row.purchase_orders.map(po => po.number).join(', ')">
                                                <span class="chip-dot dot-ok"></span>
                                                <span x-text="row.purchase_orders.length === 1 ? row.purchase_orders[0].number : row.purchase_orders.length + ' PO'"></span>
                                            </span>
                                        </template>
                                        <template x-if="!row.purchase_orders?.length">
                                            <span style="color:var(--ink-4);">-</span>
                                        </template>
                                    </td>
                                    <td style="color:var(--ink-3);" x-text="DateUtils.formatDate(row.order_date)"></td>
                                    <td style="font-weight:500;" x-text="row.customer?.name ?? '-'"></td>
                                    <td style="color:var(--ink-3);" x-text="row.warehouse?.name ?? '-'"></td>
                                    <td style="color:var(--ink-3);" x-text="DateUtils.formatDate(row.due_date)"></td>
                                    <td style="min-width:100px;">
                                        <template
                                            x-if="row.status === '{{ $draft }}' || row.status === '{{ $cancelled }}'">
                                            <span style="color:var(--ink-3);">-</span>
                                        </template>
                                        <template
                                            x-if="row.status !== '{{ $draft }}' && row.status !== '{{ $cancelled }}'">
                                            <div class="progress-cell">
                                                <span class="progress-label"
                                                    x-text="m(row.total_shipped_quantity) + ' / ' + m(row.total_quantity)"></span>
                                                <div class="progress-track">
                                                    <div class="progress-bar"
                                                        x-bind:style="'width:' + Math.min((row.total_shipped_quantity / row
                                                            .total_quantity) * 100, 100) + '%'">
                                                    </div>
                                                </div>
                                            </div>
                                        </template>
                                    </td>
                                    <td style="min-width:100px;">
                                        <template
                                            x-if="row.status === '{{ $draft }}' || row.status === '{{ $cancelled }}'">
                                            <span style="color:var(--ink-3);">-</span>
                                        </template>
                                        <template
                                            x-if="row.status !== '{{ $draft }}' && row.status !== '{{ $cancelled }}'">
                                            <div class="progress-cell">
                                                <span class="progress-label"
                                                    x-text="m(row.total_invoiced_quantity) + ' / ' + m(row.total_quantity)"></span>
                                                <div class="progress-track">
                                                    <div class="progress-bar progress-bar--invoice"
                                                        x-bind:style="'width:' + Math.min((row.total_invoiced_quantity / row
                                                            .total_quantity) * 100, 100) + '%'">
                                                    </div>
                                                </div>
                                            </div>
                                        </template>
                                    </td>
                                    <td class="num" style="text-align:right; font-weight:600;" x-text="m(row.total_amount)">
                                    </td>
                                    <td>
                                        <span :class="statusChip(row.status).chip">
                                            <span :class="statusChip(row.status).dot"></span>
                                            <span x-text="statusChip(row.status).label"></span>
                                        </span>
                                    </td>
                                    <td x-on:click.stop>
                                        <div x-data="{ open: false }" class="action-menu">
                                            <button class="btn btn-ghost btn-icon btn-sm btn--borderless"
                                                x-on:click.stop="
                                                  let wasOpen = open;
                                                  $dispatch('close-menus');
                                                  if (!wasOpen) {
                                                    let r = $el.getBoundingClientRect();
                                                    $refs.panel.style.top = (r.bottom + 6) + 'px';
                                                    $refs.panel.style.right = (window.innerWidth - r.right) + 'px';
                                                    open = true;
                                                  }
                                                ">
                                                <x-misc.icon name="more" :size="15" />
                                            </button>
                                            <div x-ref="panel" x-show="open" x-cloak x-on:close-menus.window="open = false"
                                                x-on:click.away="open = false" class="action-menu__panel">
                                                @if (auth()->user()->can('sales.sales-orders.edit'))
                                                    <template x-if="row.status === '{{ $draft }}'">
                                                        <div>
                                                            <a :href="route('sales.sales_orders.edit', row.id)" @click.stop
                                                                class="action-menu__item">
                                                                <x-misc.icon name="edit" :size="14"
                                                                    stroke="var(--ink-3)" />
                                                                Edit Draft
                                                            </a>
                                                        </div>
                                                    </template>
                                                @endif
                                                <template x-if="row.status !== '{{ $draft }}'">
                                                    <div>
                                                        <a :href="route('sales.sales_orders.show', row.id)" @click.stop
                                                            class="action-menu__item">
                                                            <x-misc.icon name="eye" :size="14"
                                                                stroke="var(--ink-3)" />Lihat
                                                            Detail
                                                        </a>
                                                        <a :href="route('sales.sales_orders.print', row.id)" target="_blank" rel="noopener" @click.stop
                                                    class="action-menu__item"><x-misc.icon name="print" :size="14"
                                                                stroke="var(--ink-3)" />Cetak SO</a>
                                                    </div>
                                                </template>
                                                @if (auth()->user()->can('sales.delivery-orders.create'))
                                                    <template x-if="row.is_deliverable">
                                                        <button class="action-menu__item"
                                                            @click.stop="handleCreateDeliveryOrder(row.id)">
                                                            <x-misc.icon name="box" :size="14"
                                                                stroke="var(--ink-3)" />Buat
                                                            Pengiriman
                                                        </button>
                                                    </template>
                                                @endif
                                                @if (auth()->user()->can('sales.invoices.create'))
                                                    <template x-if="row.is_invoicable">
                                                        <button class="action-menu__item"
                                                            @click.stop="handleCreateSalesInvoice(row.id)">
                                                            <x-misc.icon name="wallet" :size="14"
                                                                stroke="var(--ink-3)" />Buat
                                                            Tagihan
                                                        </button>
                                                    </template>
                                                @endif
                                                {{-- TODO: Add close button --}}
                                                @if (auth()->user()->can('sales.sales-orders.edit'))
                                                    <template x-if="row.status === '{{ $draft }}'">
                                                        <button class="action-menu__item" @click.stop="handleStatus(row.id, 'open')">
                                                            <x-misc.icon name="check" :size="14" stroke="var(--ink-3)" />Buka SO
                                                        </button>
                                                    </template>
                                                    <template x-if="row.status === '{{ $open }}'">
                                                        <button class="action-menu__item" @click.stop="handleStatus(row.id, 'close')">
                                                            <x-misc.icon name="lock" :size="14" stroke="var(--ink-3)" />Tutup SO
                                                        </button>
                                                    </template>
                                                    <template x-if="row.is_revertable">
                                                        <button class="action-menu__item" @click.stop="handleStatus(row.id, 'draft')">
                                                            <x-misc.icon name="chev-left" :size="14" stroke="var(--ink-3)" />Kembalikan ke Draft
                                                        </button>
                                                    </template>
                                                @endif

                                                @if (auth()->user()->can('sales.sales-orders.delete'))
                                                    <template x-if="row.is_cancellable">
                                                        <div>
                                                            <div class="action-menu__divider"></div>
                                                            <button class="action-menu__item action-menu__item--danger"
                                                                @click.stop="handleCancel(row.id)">
                                                                <x-misc.icon name="trash" :size="14"
                                                                    stroke="currentColor" />Batalkan
                                                                SO
                                                            </button>
                                                        </div>
                                                    </template>
                                                @endif
                                            </div>
                                        </div>
                                    </td>
                                </tr>
                            </template>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="table-pagination">
            <div class="pagination-actions">
                <div class="pagination-label">Per</div>
                <select x-model.number="perPage" x-on:change="page = 1; fetchData()"
                    class="btn btn-ghost btn-sm pagination-select">
                    <template x-for="n in perPageOptions" :key="n">
                        <option :value="n" x-text="n" x-bind:selected="n === perPage"></option>
                    </template>
                </select>
            </div>
            <div class="pagination-info">
                <template x-if="tableData.total === 0">
                    <span x-text="'0 dari 0'"></span>
                </template>
                <template x-if="tableData.total > 0">
                    <span
                        x-text="( (page-1)*perPage + 1 ) + '-' + Math.min(page*perPage, tableData.total) + ' dari ' + tableData.total"></span>
                </template>
            </div>
            <div class="pagination-controls">
                <div class="pagination-page-info">Halaman <strong x-text="tableData.current_page"></strong> / <strong
                        x-text="tableData.last_page"></strong></div>
                <button class="btn btn-ghost btn-sm" @click="prev()"
                    :disabled="!tableData || !tableData.prev_page_url"><x-misc.icon name="chev-left" :size="13" />
                    Prev</button>
                <button class="btn btn-ghost btn-sm" @click="next()"
                    :disabled="!tableData || !tableData.next_page_url">Next
                    <x-misc.icon name="chev-right" :size="13" /></button>
            </div>
        </div>
    </div>
@endsection

@push('scripts')
    <script>
        function datatable() {
            return {
                tableData: {
                    current_page: 1,
                    last_page: 1,
                    per_page: 10,
                    total: 0,
                    prev_page_url: null,
                    next_page_url: null,
                    data: [],
                },
                loading: false,
                perPageOptions: [10, 25, 50],
                page: 1,
                perPage: 10,
                filter: 'all',
                search: '',
                showFilters: false,
                dateFrom: '',
                dateTo: '',

                statusChip(status) {
                    const map = {
                        draft: {
                            chip: 'chip',
                            dot: 'chip-dot dot-muted',
                            label: 'Draft'
                        },
                        open: {
                            chip: 'chip chip-info',
                            dot: 'chip-dot dot-info',
                            label: 'Open'
                        },
                        closed: {
                            chip: 'chip chip-ok',
                            dot: 'chip-dot dot-ok',
                            label: 'Closed'
                        },
                        cancelled: {
                            chip: 'chip chip-bad',
                            dot: 'chip-dot dot-bad',
                            label: 'Cancelled'
                        },
                    };
                    return map[status] ?? {
                        chip: 'chip',
                        dot: 'chip-dot dot-neutral',
                        label: status
                    };
                },

                async setStatus(statusId) {
                    this.filter = statusId;
                    this.page = 1;
                    await this.fetchData();
                },

                async tableLoad() {
                    await this.fetchData();
                },

                // Same filters as the table, every page, as an Excel file
                exportXlsx() {
                    return ExportUtils.runExport(async () => {
                        const rows = await ExportUtils.fetchAllRows(route('sales.sales_orders.datatable'), {
                            status: this.filter,
                            search: this.search,
                            start_date: this.dateFrom,
                            end_date: this.dateTo,
                        });
                        await ExportUtils.exportXlsx({
                            filename: 'Pemesanan Penjualan',
                            title: 'Pemesanan Penjualan',
                            subtitle: ExportUtils.describeFilters({
                                status: this.filter === 'all' ? 'Semua' : this.statusChip(this.filter).label,
                                from: this.dateFrom,
                                to: this.dateTo,
                                search: this.search,
                            }),
                            columns: [
                                { header: 'Nomor SO', value: r => r.number },
                                { header: 'PO Terkait', value: r => (r.purchase_orders ?? []).map(po => po.number).join(', ') },
                                { header: 'Tanggal', value: r => r.order_date },
                                { header: 'Customer', value: r => r.customer?.name },
                                { header: 'Gudang', value: r => r.warehouse?.name },
                                { header: 'Jatuh Tempo', value: r => r.due_date },
                                { header: 'Qty Dipesan', value: r => r.total_quantity, type: 'number' },
                                { header: 'Qty Dikirim', value: r => r.total_shipped_quantity, type: 'number' },
                                { header: 'Qty Ditagih', value: r => r.total_invoiced_quantity, type: 'number' },
                                { header: 'Total', value: r => r.total_amount, type: 'number' },
                                { header: 'Status', value: r => this.statusChip(r.status).label }
                            ],
                            rows,
                        });
                    });
                },

                async fetchData() {
                    this.loading = true;
                    try {
                        const response = await axios.get(route('sales.sales_orders.datatable'), {
                            params: {
                                page: this.page,
                                per_page: this.perPage,
                                status: this.filter,
                                search: this.search,
                                start_date: this.dateFrom,
                                end_date: this.dateTo,
                            },
                        });
                        console.log('Response data:', response.data);
                        this.tableData = response.data;
                    } catch (error) {
                        Toast.fire({
                            icon: 'error',
                            title: 'Terjadi kesalahan saat memuat data. Silakan coba lagi.'
                        });
                    } finally {
                        this.loading = false;
                    }
                },

                // async next
                async next() {
                    console.log('Current page:', this.page, 'Last page:', this.tableData.last_page);
                    if (this.tableData && this.page < this.tableData.last_page) {
                        this.page++;
                        await this.fetchData();
                    }
                },

                async prev() {
                    if (this.tableData && this.page > 1) {
                        this.page--;
                        await this.fetchData();
                    }
                },

                m(v) {
                    return NumberUtils.formatNumericIntoMask(v);
                },

                async handleStatus(id, action) {
                    const verb = {
                        close: 'menutup',
                        open: 'membuka',
                        draft: 'mengembalikan ke draft',
                    }[action];
                    const text = {
                        close: 'Sisa barang yang belum dikirim tidak akan diproses lagi.',
                        draft: 'Uang muka yang sudah diposting akan dibalik dan diposting ulang saat SO dibuka lagi.',
                    }[action];
                    const result = await Swal.fire({
                        title: action === 'draft' ? `Kembalikan SO ini ke draft?` : `Apakah Anda yakin ingin ${verb} SO ini?`,
                        text,
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: { close: 'Ya, tutup', open: 'Ya, buka', draft: 'Ya, kembalikan' }[action],
                        cancelButtonText: 'Batal',
                        reverseButtons: true,
                    });
                    if (!result.isConfirmed) {
                        return;
                    }

                    Swal.fire({
                        title: 'Memproses...',
                        allowOutsideClick: false,
                        didOpen: () => {
                            Swal.showLoading();
                        }
                    });
                    try {
                        const response = await axios.post(route('sales.sales_orders.' + action, id));
                        Swal.close();
                        Toast.fire({
                            icon: 'success',
                            title: response.data.message
                        });
                        await this.fetchData();
                    } catch (error) {
                        Swal.close();
                        Toast.fire({
                            icon: 'error',
                            title: error.response?.data?.message ?? `Terjadi kesalahan saat ${verb} SO. Silakan coba lagi.`
                        });
                    }
                },

                async handleCancel(id) {
                    Swal.fire({
                        title: 'Apakah Anda yakin ingin membatalkan SO ini?',
                        text: 'Pengiriman dan tagihan dari SO ini juga akan dibatalkan.',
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
                                    'sales.sales_orders.cancel', id));
                                Swal.close();
                                Toast.fire({
                                    icon: 'success',
                                    title: response.data.message
                                });
                                await this.fetchData();
                            } catch (error) {
                                Swal.close();
                                let message = 'Terjadi kesalahan saat membatalkan SO. Silakan coba lagi.';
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
