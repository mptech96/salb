export type TransportKind = "cars" | "drivers";
type AccessSession = {permissions?: string[];user?: {role?: {role_code?: string | null} | null;permissions?: string[];is_support_mode?: boolean;support_access_level?: string | null;support_capabilities?: string[]}} | null;
export function canEditTransport(session:AccessSession,kind:TransportKind,edit=false):boolean {
  const user=session?.user;if(!user)return false;
  if(user.is_support_mode)return user.support_access_level==="WRITE"&&(user.support_capabilities||[]).includes(`${edit?"PUT":"POST"}:${kind}.${edit?"update":"store"}`);
  if(String(user.role?.role_code||"").toUpperCase()==="SUPER_ADMIN")return false;
  const manager=["MANAGER","COMPANY_MANAGER","COMPANY_ADMIN","COMPANY_OWNER","ADMIN"].includes(String(user.role?.role_code||"").toUpperCase());
  return manager||(session?.permissions||user.permissions||[]).includes(kind==="drivers"?"drivers.manage":`cars.${edit?"update":"create"}`);
}
export const carBlank={branch_id:"",car_number:"",plate_number:"",ownership_type:"COMPANY",owner_party_id:"",owner_name:"",vehicle_type:"شاحنة",make_name:"",model_name:"",model_year:"",driver_id:"",notes:"",is_active:true};
export const driverBlank={branch_id:"",driver_name:"",phone:"",affiliation_type:"COMPANY",affiliation_id:"",id_number:"",license_number:"",notes:"",is_active:true};
export type TransportForm=typeof carBlank & typeof driverBlank;
export type TransportMeta={branches:TransportOption[];suppliers:TransportOption[];customers:TransportOption[];drivers:TransportOption[]};
type TransportOption={id:number;branch_name:string;supplier_name:string;customer_name:string;driver_name:string};
export function transportForm(initial:Record<string,unknown>={}):TransportForm {
  const form={...carBlank,...driverBlank};for(const key of Object.keys(form) as (keyof TransportForm)[]){if(key!=="is_active"&&initial[key]!=null)form[key]=String(initial[key]);}form.is_active=Number(initial.is_active??1)===1;form.plate_number=form.plate_number.replace(/\$/g,"").trim();return form;
}
export function transportPayload(kind:TransportKind,form:TransportForm):Record<string,unknown> {
  const fields=kind==="cars"?carBlank:driverBlank;const out:Record<string,unknown>=Object.fromEntries(Object.keys(fields).map(key=>[key,form[key as keyof TransportForm]]));
  for(const key of kind==="cars"?["branch_id","driver_id","owner_party_id","model_year"]:["branch_id","affiliation_id"])out[key]=out[key]?Number(out[key]):null;
  if(kind==="cars")out.plate_number=form.plate_number.replace(/\$/g,"").trim();return out;
}
export type ShipmentTransport={id:string|number;branch_id?:string|number|null};
/** Membership in fresh shipments/meta proves active tenant visibility; existing branch rule remains unchanged. */
export function eligibleShipmentTransport<T extends ShipmentTransport>(rows:T[],id:string|number|undefined,branch:string|number|null|undefined):T|undefined {
  return rows.find(row=>String(row.id)===String(id)&&(!row.branch_id||Number(row.branch_id)===Number(branch)));
}
export function transportError(error:unknown,fallback:string):string {
  const e=error as {response?:{data?:{message?:unknown;errors?:Record<string,unknown>}}};const data=e?.response?.data;
  const details=Object.values(data?.errors||{}).flat().filter((v):v is string=>typeof v==="string");return details.length?details.join("\n"):typeof data?.message==="string"?data.message:fallback;
}

export function sameShipmentTransportContext(a:Record<string,unknown>,b:Record<string,unknown>):boolean {
  return ["id","branch_id","shipment_type","supplier_id","customer_id","car_id","driver_id"].every(key=>String(a[key]??"")===String(b[key]??""));
}

export const carOwnershipNames:Record<string,string>={COMPANY:"الشركة",SUPPLIER:"مورد",CUSTOMER:"عميل",CARRIER:"ناقل / شركة نقل",OTHER:"طرف آخر"};
export const driverAffiliationNames:Record<string,string>={COMPANY:"الشركة",SUPPLIER:"مورد",CUSTOMER:"عميل",CARRIER:"ناقل",INDEPENDENT:"مستقل"};
