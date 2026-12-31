import type {UiId,UiNumber} from "./shipment-page-types";
import type {InvoiceMeta} from "./invoice-page-types";
export type CommercialLine={id?:number;item_id:UiId;description?:string|null;quantity?:UiNumber;unit_code?:string;price_unit?:string;unit_price?:UiNumber;discount_amount?:UiNumber;tax_code_id?:UiId|null;item_code?:string;item_name?:string;uom_version?:string;uom_price_snapshot?:UiNumber;tax_amount?:UiNumber;subtotal?:UiNumber;total_amount?:UiNumber};
export type CommercialForm={branch_id:UiId;customer_id?:UiId|null;supplier_id?:UiId|null;document_number:string;document_date:string;valid_until?:string;expected_delivery_date?:string;currency_code:string;exchange_rate:UiNumber;discount_amount:UiNumber;notes?:string|null;terms?:string|null;items:CommercialLine[]};
export type CommercialRow=Omit<CommercialForm,"items">&{id:number;status:string;customer_name?:string;supplier_name?:string;branch_name?:string;subtotal?:UiNumber;tax_amount?:UiNumber;total_amount?:UiNumber};
export type CommercialDetail={document:CommercialRow;lines:CommercialLine[]};
export type CommercialMeta=Omit<InvoiceMeta,"items"|"branches">&{branches?:{id:number;branch_name:string;branch_code?:string}[];items?:{id:number;item_code:string;item_name:string;item_type?:string;track_inventory?:UiNumber;inventory_quantity_version?:string;base_unit_code?:string;commercial_unit_code?:string;unit_name?:string;default_sell_price?:UiNumber;default_buy_price?:UiNumber}[]};
export type CommercialFilters={search:string;status:string;branch_id:string;party_id:string;date_from:string;date_to:string};
