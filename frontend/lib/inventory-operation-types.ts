/** Contracts read from InventoryOperationController/meta and InventoryOperationService/details. */
import type {Dispatch,SetStateAction} from "react";
import type {UiNumber} from "./shipment-page-types";
export type OperationLineEditor={item_id:string;qty_kg:string;quantity:string;unit_code:string;market_value_per_kg:string;allocation_percent:string;total_cost:string;notes:string};
export type OperationCostEditor={cost_type:string;amount:string;currency_code:string;exchange_rate:string;payment_status:string;financial_account_id:string;notes:string};
export type OperationForm={operation_type:string;operation_date:string;from_branch_id:string;to_branch_id:string;allocation_method:string;loss_gain_reason:string;notes:string;from_lines:OperationLineEditor[];to_lines:OperationLineEditor[];costs:OperationCostEditor[]};
export type OperationRow={id:number;operation_number:string;operation_type:string;operation_date:string;from_branch_name?:string|null;to_branch_name?:string|null;status:string;input_cost?:UiNumber;input_weight_kg?:UiNumber;output_weight_kg?:UiNumber;loss_qty_kg?:UiNumber;loss_gain_reason?:string|null};
export type OperationItem={id:number;item_name:string;item_code?:string|null;inventory_quantity_version?:string;uom_units?:{code:string}[]};
export type OperationBalance={item_id:number;branch_id:number;balance_kg?:UiNumber};
export type OperationMeta={branches?:{id:number;branch_name:string}[];items?:OperationItem[];inventory?:OperationBalance[];currencies?:{currency_code:string;currency_name:string}[];base_currency?:string};
export type OperationStoredLine={id:number;line_type:string;item_code?:string|null;item_name?:string|null;total_cost?:UiNumber;unit_cost_per_kg?:UiNumber;input_lot_number?:string|null;output_lot_number?:string|null;uom_version?:string;quantity?:UiNumber;qty_kg?:UiNumber;unit_code?:string};
export type OperationDetailData={operation:OperationRow;lines:OperationStoredLine[];operation_costs:{id:number;cost_type:string;amount?:UiNumber;currency_code?:string;payment_status?:string}[]};
export type OperationDialog={open:boolean;type:"success"|"error"|"warning"|"info"|"confirm";title:string;message:string};
export type OperationLinesProps={title:string;kind:"from_lines"|"to_lines";lines:OperationLineEditor[];items:OperationItem[];setLine:(kind:"from_lines"|"to_lines",index:number,key:keyof OperationLineEditor,value:string)=>void;setForm:Dispatch<SetStateAction<OperationForm>>;form:OperationForm;showAllocation?:boolean;allocationMethod?:string;availableFor?:(itemId:string)=>number};
