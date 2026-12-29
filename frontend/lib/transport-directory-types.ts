import type {TransportForm} from "./transport-editor";
type Id=string|number|null;
export type DirectoryForm=Partial<Omit<TransportForm,"branch_id"|"driver_id"|"owner_party_id"|"affiliation_id"|"model_year">>&{id?:number;branch_id?:Id;driver_id?:Id;owner_party_id?:Id;affiliation_id?:Id;model_year?:Id};
export type CarRow=Omit<DirectoryForm,"is_active">&{id:number;is_active?:number|boolean;branch_name?:string;driver_name?:string;weighbridge_count?:number;shipment_count?:number};
export type DriverRow=Omit<DirectoryForm,"is_active">&{id:number;is_active?:number|boolean;affiliation_name?:string;weighbridge_count?:number};
export type DirectoryDialog={open:boolean;type:"info"|"error"|"success";title:string;message:string};
export type ApiMessageError={response?:{data?:{message?:string}}};
