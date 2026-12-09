# Changelog

All notable changes to PPI Backoffice are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). The project has no version tags yet, so released entries are grouped by date. New work goes under **Unreleased** until it is merged into `main`.

Each entry should say what changed for the user, plus anything a deployer must do (migrations, permissions, config).

## [Unreleased]

### Added
- **Projected HPP from open POs.** Shows what HPP will be once every Open PO has arrived at its PO price, without putting PO stock into inventory.
  - Only Open POs count, and only the quantity not received yet. Draft, Closed and Cancelled POs are left out. A PO that will never arrive should be closed or cancelled so it stops counting.
  - The incoming cost follows the goods receipt: price after line discount, minus the PO header discount, plus the PO's inventory costs shared by quantity.
  - **Stok page:** new "Masuk (PO)" and "Proyeksi HPP" columns, for all warehouses together and per warehouse in the expanded row. A warehouse with only a PO on the way now shows up there too. The export has both columns.
  - **Product page:** a new "HPP & Proyeksi" section shows current HPP, incoming qty, projected HPP, the per-warehouse figures and the Open POs behind it.
  - **PO form:** under each line's Est. HPP, "HPP gudang X → Y" shows the selected warehouse's HPP now and after this PO and the other Open POs arrive. Hover for the breakdown.
  - Nothing is stored: stock, batches and journals are untouched.
- **Projected HPP in the SO Profit Preview.** "Estimasi HPP" now uses projected HPP (stock on hand plus Open POs still to arrive) instead of current HPP, so an SO for goods not yet in stock no longer shows HPP 0 and a 100% margin. A line with neither stock nor an Open PO is called out under the preview. It is only an estimate: the HPP actually booked still comes from the batch delivered.
- **Reference number on every document detail page.** PO, Penerimaan Barang, Tagihan Pembelian, SO, Pengiriman and Tagihan Penjualan detail pages show "No. Referensi" next to the date ("-" when empty).
- **Reference number on every document list.** PO, Penerimaan Barang, Tagihan Pembelian, SO, Pengiriman and Tagihan Penjualan lists have a "No. Referensi" column, the search matches it, and the Excel export includes it.
- **Nomor Transportasi on goods receipts, one product per receipt.**
  - A goods receipt now holds exactly one product. A new receipt starts with the first PO item still open; switch the product in the row if needed. Make another receipt for each other product on the PO. Older receipts with several products are left as they are, but a draft must be cut down to one product before it can be finished.
  - New "Nomor Transportasi" field (max 40 characters), required to finish a receipt. It shows on the detail page, the printout and as a column in the list and its export, and the list search matches it.
  - The batch number is now the transportation number instead of the generated `KODE-YYMMDD-NN`. If that number was already used for the same product (including by a cancelled receipt), it gets "-2", "-3", and so on.
  - **Deploy:** run migration `2026_12_09_000001_add_transportation_number_to_goods_receipts_table`.

### Removed
- **PO ↔ SO linking** (added 2026-12-07). The "PO Terkait" picker on the SO form and detail page, the "SO Terkait" column and stat cards on the PO list, the "PO Terkait" column on the SO list and the linked SO on the PO detail page are gone. Use the reference number instead. Back to Draft stays.
  - **Deploy:** run migration `2026_12_09_000000_drop_sales_order_id_from_purchase_orders_table`. It drops `purchase_orders.sales_order_id`, so existing PO–SO links are lost.

### Fixed
- **Back to Draft was hidden when an order only had a draft delivery or receipt.** "Buat Pengiriman" / "Terima Barang" saves a draft straight away, and that draft blocked "Kembalikan ke Draft" on the SO/PO. Now only a finished delivery or receipt blocks it; draft ones are cancelled when the order goes back to draft.
- **PO links on the product page.** The Open PO numbers under "HPP & Proyeksi" showed as default blue underlined links. They now use the app's ink colour with a yellow underline on hover. Users without permission to view POs see the number as plain text instead of a link that ends in an error.
- **Dark summary card text.** On the Stok and Biaya pages, the number and label on the dark "Total" card were dark on dark and hard to read. They are light again.
- **Cancelling a purchase invoice now undoes its HPP correction.**
  - Before, the batch kept the invoiced cost after the invoice was cancelled, so HPP and the inventory account no longer matched.
  - The batch goes back to the cost it had without that invoice. Other invoices on the same batch keep their correction.
  - If units were sold at the invoiced cost before the cancel, their difference moves from HPP (COGS) back to Inventory (or the other way for a cheaper invoice), so the inventory account still equals the stock value.
  - Invoices opened before the earlier HPP fix are reversed with the new calculation, which may not exactly undo what the old one did. Check the batch cost after cancelling one of those.
- **Goods receipt HPP now includes the PO header discount.**
  - Before, a 10% PO discount was ignored at receipt, so the batch cost and the GR journal stayed 10% too high until the invoice arrived.
  - The discount is shared over the lines by value. The HPP preview on the goods receipt form shows the same number.
- **Purchase invoice journal now matches the stock value.**
  - GRNI is cleared at exactly what the goods receipt booked, so it no longer stays open when the invoice price differs.
  - The price difference goes to **Inventory** for units still in stock and to **HPP (COGS)** for units already sold. A lower invoice price is credited.
  - The PI header discount is now part of the inventory cost and is no longer posted to the purchase discount account. Inventory costs on the invoice now clear GRNI instead of being debited to their own account. Non-inventory costs and tax are posted as before.
  - **Deploy:** the Inventory and HPP (COGS) accounts must be set in Pengaturan Akun before a purchase invoice is opened. Invoices and receipts posted before this change keep their old journals.
- **HPP correction when a purchase invoice is opened.**
  - A partial invoice no longer lowers the batch cost. Before, invoicing 4 of 10 units at the receipt price could turn the cost negative.
  - Units sold before the invoice keep their share of a price change, so the stock left gets the invoiced price instead of more.
  - Opening an invoice for a batch that was already sold out no longer fails with a division-by-zero error.
  - A price change on one product no longer changes the cost of other products on the same invoice. Header discount is shared by line value and inventory costs by quantity.
  - Batches corrected before this fix keep their current cost. Check any batch from a partial invoice if its HPP looks wrong.
- **Row "⋯" menus on phones.**
  - On iPhone Safari, tapping "⋯" in a list (SO, PO, delivery, invoices, payables, receivables, expenses, cash) did nothing: the menu opened but iOS clipped it inside the table's sideways scroll area.
  - A menu that doesn't fit below its row now opens above it, stays inside the screen, and scrolls when it fits neither way, so no option is cut off.
  - The Master Data lists (Produk, Kontak, User, Akun) use the same menu now, so their menus no longer get cut off inside the table on phones and tablets.

## 2026-12-07

Commits `72a4013`, `6fba754` and `b621eaf` (merged from `revision/form-status`), plus `dcc5510` and `38f1165` on `main`.

### Added
- **Link POs to an SO.** An SO can now reference many Purchase Orders, but each PO can belong to only one SO.
  - SO create/edit has a "PO Terkait" multi-select. It offers Open and Closed POs from the same company that no other SO has taken, plus this SO's own POs.
  - The SO detail page lists linked POs and has an "Ubah PO" button, so links can still change after the SO is opened.
  - The PO detail page shows the linked SO number.
  - The link is a reference only: it does not copy items or check quantities.
- **Back to Draft for PO and SO.** Any user with the edit permission can send an Open PO/SO back to Draft, as long as it has no goods receipt or delivery that isn't cancelled. The posted down payment is reversed (journal reversed, cash transaction cancelled) and posted again when the document is reopened. The button is on the detail page and in the list row menu.
- **SO link overview on the Purchase Order list.**
  - Three stat cards sit above the list: "PO Aktif", "Terhubung ke SO" (with the share of active POs) and "Belum Terhubung" (Open/Closed POs with no SO).
  - The counts follow the search and date filters. Clicking a card filters the list.
  - A new "SO Terkait" column shows a green chip with the SO number, or an amber "Belum terhubung" chip for Open/Closed POs with no SO.
  - The Excel export follows the card filter and includes the SO column.
- **Linked POs on the Sales Order list.**
  - A new "PO Terkait" column shows the PO number when one PO is linked, or "N PO" when there are several (hover to see all the numbers). SOs with no PO show "-".
  - The list search also matches linked PO numbers.
  - The Excel export lists the linked PO numbers.

### Changed
- Cancelling an SO unlinks its POs, so another SO can pick them.
- Cancelling a PO removes it from its SO.
- `graphify-out/` is no longer tracked in git (now in `.gitignore`). Rebuild the knowledge graph locally with `graphify update .`.

### Fixed
- Cancelling a PO/SO that had been sent back to draft and then reopened no longer fails when reversing its down payment journal. Entries that are already reversed are now skipped.

### Deployment
- Run the new migration `2026_12_07_000000_add_sales_order_id_to_purchase_orders_table`. It adds a nullable `purchase_orders.sales_order_id` column.
- New routes use existing permissions, so no permission changes are needed:
  - `POST purchasings/purchase-orders/{id}/draft` (`purchasing.purchase-orders.edit`)
  - `POST sales/sales-orders/{id}/draft` (`sales.sales-orders.edit`)
  - `PUT sales/sales-orders/{id}/purchase-orders` (`sales.sales-orders.edit`)

## 2026-11-16

### Changed
- Contact and product seeders are disabled.

## 2026-11-09

### Added
- Neraca (balance sheet) report: period presets and a date range.

### Fixed
- The native select chevron is now inset from the border.

## 2026-11-04

### Added
- Stock inventory overview page.

## 2026-11-01

### Changed
- The UI accent changed from orange to the brand yellow; favicons and the og-image were regenerated to match.

## 2026-10-31

### Added
- Super Admin can cancel Open SOs/POs, which also cancels their deliveries/goods receipts and invoices.
- Cancel action on transaction forms.

## 2026-10-30

### Added
- Contacts can be added directly from transaction forms.

### Changed
- The payment amount defaults to the remaining amount.

## 2026-10-29

### Added
- User guide document.

### Fixed
- Overdue day calculation; legacy services removed.
