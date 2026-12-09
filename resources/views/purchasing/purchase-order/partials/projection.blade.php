<script>
    // Projected HPP per PO line: the warehouse's stock and other open POs, plus this line at its Est. HPP.
    // Merged into the PO form with Object.assign in init().
    window.poProjection = {
        projections: {},

        async loadProjections() {
            const productIDs = [...new Set(this.formData.details.map(d => d.product_id).filter(Boolean))];
            if (!this.formData.warehouse_id || productIDs.length === 0) {
                this.projections = {};
                return;
            }
            try {
                const response = await axios.get(route('purchasings.purchase_orders.projected_costs'), {
                    params: {
                        warehouse_id: this.formData.warehouse_id,
                        product_ids: productIDs,
                        exclude_id: this.formData.id || null,
                    },
                });
                this.projections = response.data || {};
            } catch (error) {
                // The projection is only a hint, so a failed load just hides it
                console.error('Error loading projected HPP:', error);
                this.projections = {};
            }
        },

        projectionFor(it) {
            if (!this.formData.warehouse_id || !it.product_id) {
                return null;
            }
            const p = this.projections[it.product_id] || {};
            const onHandQty = Number(p.on_hand_quantity || 0);
            const otherQty = Number(p.incoming_quantity || 0);
            const lineQty = this.n(it.quantity);
            const totalQty = onHandQty + otherQty + lineQty;
            if (totalQty <= 0) {
                return null;
            }
            const totalValue = Number(p.on_hand_value || 0) + Number(p.incoming_value || 0) + lineQty * this.n(it.unit_cost);

            return {
                current: onHandQty > 0 ? Number(p.average_unit_cost) : null,
                projected: totalValue / totalQty,
                onHandQty,
                otherQty,
            };
        },

        projectionTitle(it) {
            const p = this.projectionFor(it);
            if (!p) {
                return '';
            }
            const f = v => NumberUtils.formatNumericIntoMask(Math.round(v));

            return 'Stok gudang: ' + f(p.onHandQty) + (p.current !== null ? ' @ ' + f(p.current) : '') +
                '\nPO Open lain belum diterima: ' + f(p.otherQty) +
                '\nPO ini: ' + f(this.n(it.quantity)) + ' @ ' + f(this.n(it.unit_cost));
        },
    };
</script>
