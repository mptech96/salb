import type {UiId,UiNumber} from "./shipment-page-types";
import type {InvoiceRow} from "./invoice-page-types";
import type {PrintReturn} from "./document-print-types";
export type ReturnRow=PrintReturn["return"];
export type ReturnLine=NonNullable<PrintReturn["lines"]>[number]&{returnable_qty?:UiNumber;returned_qty?:UiNumber;item_type_snapshot?:string;return_quantity?:UiNumber};
export type ReturnDetail={return:ReturnRow;lines?:ReturnLine[]};
export type ReturnSourceInvoice=InvoiceRow&{party_name?:string};
export type ReturnDraft={id:number|null;return_type:string;return_date:string;source_invoice_id:UiId;notes:string;lines:(ReturnLine&{return_quantity:string})[];source:ReturnSourceInvoice|null};
export type ReturnMeta={source_invoices?:ReturnSourceInvoice[]};
