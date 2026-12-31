/** Accounts tree/create DTOs from AccountController and the accounts schema. */
import type {UiId,UiNumber} from "./shipment-page-types";
export type AccountRow={id:UiId;parent_id?:UiId|null;account_code:string;account_name:string;account_type:string;normal_side?:string;account_path?:string|null;is_group?:UiNumber;is_active?:UiNumber;allow_cost_center?:UiNumber;notes?:string|null;label?:string|null;code?:string|null;type?:string|null};
export type AccountDraft={account_code:string;account_name:string;account_type:string;normal_side:string;parent_id:UiId;is_group:number;allow_cost_center:number;notes:string};
