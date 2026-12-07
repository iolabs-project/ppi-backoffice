{{--
    Multi-select of POs linked to the SO (reference only). Expects in the Alpine scope:
    `purchaseOrderOptions` (from SalesOrderService::fetchLinkablePurchaseOrders) and `formData.purchase_order_ids`.
--}}
<div style="grid-column:1 / -1;">
    <x-misc.field label="PO Terkait" name="purchase_order_ids">
        <x-misc.select
            display="formData.purchase_order_ids.length ? formData.purchase_order_ids.length + ' PO dipilih' : 'Pilih PO (opsional)'"
            hasValue="formData.purchase_order_ids.length" placeholder="Cari nomor PO atau supplier...">
            <template
                x-for="po in purchaseOrderOptions.filter(po => !q || (po.number + ' ' + (po.supplier || '')).toLowerCase().includes(q.toLowerCase()))"
                :key="po.id">
                <div class="dropdown-item" @click.stop="
                    formData.purchase_order_ids.includes(po.id)
                        ? formData.purchase_order_ids = formData.purchase_order_ids.filter(id => id !== po.id)
                        : formData.purchase_order_ids.push(po.id)">
                    <input type="checkbox" :checked="formData.purchase_order_ids.includes(po.id)"
                        style="pointer-events:none;" />
                    <span class="mono" style="font-weight:600;" x-text="po.number"></span>
                    <span style="flex:1; color:var(--ink-3); overflow:hidden; white-space:nowrap; text-overflow:ellipsis;"
                        x-text="(po.supplier || '-') + ' · ' + (po.order_date || '-')"></span>
                    <span class="chip" x-text="po.status"></span>
                </div>
            </template>
            <template
                x-if="!purchaseOrderOptions.some(po => !q || (po.number + ' ' + (po.supplier || '')).toLowerCase().includes(q.toLowerCase()))">
                <div class="dropdown-empty">Tidak ada PO Open/Closed yang tersedia</div>
            </template>
        </x-misc.select>
    </x-misc.field>
    <div style="display:flex; flex-wrap:wrap; gap:6px; margin-top:8px;" x-show="formData.purchase_order_ids.length">
        <template x-for="id in formData.purchase_order_ids" :key="id">
            <span class="chip chip-accent">
                <span class="mono" x-text="purchaseOrderOptions.find(po => po.id === id)?.number || ('PO #' + id)"></span>
                <button type="button" title="Hapus" style="background:none; border:0; padding:0; cursor:pointer; color:inherit; line-height:1;"
                    @click="formData.purchase_order_ids = formData.purchase_order_ids.filter(x => x !== id)">&times;</button>
            </span>
        </template>
    </div>
</div>
