<div x-data="productModule()" x-init="fetchData()" x-show="tab === 'produk'" x-cloak>
    <div class="card" style="overflow:hidden;">
        <div class="master-toolbar" style="justify-content: space-between">
            <div class="master-search">
                <span class="master-search__icon"><x-misc.icon name="search" :size="14"
                        stroke="var(--ink-4)" /></span>
                <input class="input master-search__input" placeholder="Cari produk..." x-model="search"
                    x-on:input.debounce.400ms="handleSearch(search)" />
            </div>
            @if (auth()->user()->can('master.products.create'))
                <button class="btn btn-primary btn-sm" x-on:click="modal = 'add_product'">
                    <x-misc.icon name="plus" :size="14" /> Tambah Produk
                </button>
            @endif
        </div>
        <div class="tbl-scroll">
            <table class="tbl">
                <thead>
                    <tr>
                        <th>Kode</th>
                        <th>Nama Produk</th>
                        <th>Kategori</th>
                        <th>Satuan</th>
                        <th>Status</th>
                        <th style="width:40px;"></th>
                </thead>
                <tbody>
                    <template x-if="loading">
                        <tr>
                            <td colspan="6" style="text-align:center; color:var(--ink-3); padding:20px;">Memuat data...
                            </td>
                        </tr>
                    </template>
    
                    <template x-if="!loading && tableData.data.length === 0">
                        <tr>
                            <td colspan="6" style="text-align:center; color:var(--ink-3); padding:20px;">Tidak ada data
                            </td>
                        </tr>
                    </template>
                    <template x-if="!loading && tableData.data.length > 0">
                        <template x-for="(row, i) in tableData.data" :key="row.id">
                            <tr class="row-tap" style="cursor:pointer;">
                                <td class="mono" style="font-weight:600; font-size:12px; color:var(--ink-4);"
                                    x-text="row.code">
                                </td>
                                <td>
                                    <div style="font-weight:600; font-size:13px;" x-text="row.name"></div>
                                    <div x-show="row.description" style="font-size:11px; color:var(--ink-4);"
                                        x-text="row.description">
                                    </div>
                                </td>
                                <td><span class="chip" x-text="row.category.name"></span></td>
                                <td style="color:var(--ink-3); font-size:13px;" x-text="row.unit.symbol"></td>
                                {{-- <td class="num" style="text-align:right; font-size:13px;" x-text="p.stok ?? 0"></td> --}}
                                <template x-if="row.deleted_at">
                                    <td><x-misc.status-badge status="inactive" /></td>
                                </template>
                                <template x-if="!row.deleted_at">
                                    <td><x-misc.status-badge status="active" /></td>
                                </template>
                                <td x-on:click.stop>
                                    <div class="action-menu" x-data="{ open: false }">
                                        <button class="btn btn-ghost btn-icon btn-sm" style="border:none;"
                                            x-on:click="open = !open; open && $nextTick(() => placeMenu($el, $refs.panel))"
                                            x-on:click.outside="open = false">
                                            <x-misc.icon name="more" :size="15" />
                                        </button>
                                        <div x-ref="panel" class="action-menu__panel" x-show="open" x-cloak x-on:click="open = false">
                                            <a :href="route('master.products.show', row.id)" @click.stop
                                                class="action-menu__item">
                                                <x-misc.icon name="eye" :size="14" stroke="var(--ink-3)" />
                                                Detail Produk
                                            </a>
                                            @if (auth()->user()->can('master.products.edit'))
                                                <button class="action-menu__item" x-on:click="openEditModal(row)">
                                                    <x-misc.icon name="edit" :size="14" /> Edit Produk
                                                </button>
                                            @endif
                                            @if (auth()->user()->can('master.products.delete'))
                                                <template x-if="!row.deleted_at">
                                                    <button class="action-menu__item action-menu__item--danger"
                                                        x-on:click="handleStatus(row)">
                                                        <x-misc.icon name="trash" :size="14" /> Nonaktifkan
                                                    </button>
                                                </template>
                                                <template x-if="row.deleted_at">
                                                    <button class="action-menu__item" x-on:click="handleStatus(row)">
                                                        <x-misc.icon name="refresh" :size="14" /> Aktifkan
                                                    </button>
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
                <button class="btn btn-ghost btn-sm" @click="prev()" :disabled="!tableData || !tableData.prev_page_url">
                    <x-misc.icon name="chev-left" :size="13" />Prev
                </button>
                <button class="btn btn-ghost btn-sm" @click="next()" :disabled="!tableData || !tableData.next_page_url">
                    Next<x-misc.icon name="chev-right" :size="13" />
                </button>
            </div>
        </div>
    </div>

    @include('master.partials.modals.product-modal')
</div>

@push('product-scripts')
    <script>
        function productModule() {
            return {
                search: '',
                tableData: {
                    current_page: 1,
                    last_page: 1,
                    per_page: 10,
                    total: 0,
                    data: []
                },
                loading: false,
                page: 1,
                perPage: 10,
                perPageOptions: [10, 25, 50],
                form: {
                    id: null,
                    code: null,
                    name: null,
                    description: null,
                    category_id: null,
                    unit_id: null,
                },

                async fetchData() {
                    this.loading = true;
                    try {
                        const r = await axios.get(route('master.products.datatable'), {
                            params: {
                                page: this.page,
                                per_page: this.perPage,
                                search: this.search
                            }
                        });
                        this.tableData = r.data;
                    } catch {
                        Toast.fire({
                            icon: 'error',
                            title: 'Terjadi kesalahan saat memuat data.'
                        });
                    } finally {
                        this.loading = false;
                    }
                },
                next() {
                    if (this.page < this.tableData.last_page) {
                        this.page++;
                        this.fetchData();
                    }
                },
                prev() {
                    if (this.page > 1) {
                        this.page--;
                        this.fetchData();
                    }
                },
                handleSearch(q) {
                    this.search = q;
                    this.page = 1;
                    this.fetchData();
                },
                async handleStatus(row) {
                    const confirm = await Swal.fire({
                        title: row.deleted_at ? 'Aktifkan kembali produk ini?' : 'Nonaktifkan produk ini?',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Ya',
                        cancelButtonText: 'Batal',
                        reverseButtons: true
                    });
                    if (!confirm.isConfirmed) return;

                    Swal.fire({
                        title: 'Memproses...',
                        allowOutsideClick: false,
                        didOpen: () => Swal.showLoading()
                    });
                    try {
                        const r = await axios.post(route('master.products.status', row.id));
                        Swal.close();
                        Toast.fire({
                            icon: 'success',
                            title: r.data.message
                        });
                        await this.fetchData();
                    } catch (e) {
                        Swal.close();
                        Toast.fire({
                            icon: 'error',
                            title: e.response?.data?.message || 'Gagal mengubah status.'
                        });
                    }
                },

                openCreateModal() {
                    this.form = {
                        id: null,
                        code: null,
                        name: null,
                        description: null,
                        category_id: null,
                        unit_id: null,
                        has_batches: false,
                    };
                    this.modal = 'add_product';
                },

                openEditModal(product) {
                    this.form = {
                        id: product.id,
                        code: product.code,
                        name: product.name,
                        description: product.description,
                        category_id: product.category_id,
                        unit_id: product.unit_id,
                        has_batches: !!product.has_batches,
                    };
                    this.modal = 'edit_product';
                },

                async handleCreate() {
                    if (!FormValidation.validateRequired(this.$root)) {
                        return;
                    }
                    
                    Swal.fire({
                        title: 'Konfirmasi Pembuatan Produk',
                        text: 'Apakah anda yakin ingin membuat produk baru dengan data yang telah diisi?',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Ya, buat produk',
                        cancelButtonText: 'Batal',
                        reverseButtons: true,
                    }).then(async (result) => {
                        if (result.isConfirmed) {
                            let body = {
                                ...this.form,
                            };

                            Swal.fire({
                                title: 'Memproses penyimpanan Produk...',
                                allowOutsideClick: false,
                                didOpen: () => {
                                    Swal.showLoading();
                                }
                            });

                            try {
                                const response = await axios.post(
                                    route('master.products.store'), body
                                );
                                this.modal = null;
                                Swal.close();
                                Toast.fire({
                                    icon: 'success',
                                    title: response.data.message
                                });
                                await this.fetchData();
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
                    });
                },

                async handleUpdate() {
                    if (!FormValidation.validateRequired(this.$root)) {
                        return;
                    }
                    
                    Swal.fire({
                        title: 'Konfirmasi Perubahan Produk',
                        text: 'Apakah anda yakin ingin memperbarui produk dengan data yang telah diisi?',
                        icon: 'warning',
                        showCancelButton: true,
                        confirmButtonText: 'Ya, perbarui produk',
                        cancelButtonText: 'Batal',
                        reverseButtons: true,
                    }).then(async (result) => {
                        if (result.isConfirmed) {
                            let body = {
                                ...this.form,
                            };

                            Swal.fire({
                                title: 'Memproses perubahan Produk...',
                                allowOutsideClick: false,
                                didOpen: () => {
                                    Swal.showLoading();
                                }
                            });

                            try {
                                const response = await axios.put(
                                    route('master.products.update', this.form.id), body
                                );
                                this.modal = null;
                                Swal.close();
                                Toast.fire({
                                    icon: 'success',
                                    title: response.data.message
                                });
                                await this.fetchData();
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
                    });
                }
            };

        }
    </script>
@endpush
