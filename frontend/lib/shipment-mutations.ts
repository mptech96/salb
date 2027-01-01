export type ShipmentMutationPolicy={can_edit:boolean;can_delete:boolean;restricted_fields:string[];reason?:string|null;cards_preserved_on_delete?:boolean};
type Session={permissions?:string[];user?:{role?:{role_code?:string|null}|null;permissions?:string[];is_support_mode?:boolean;support_access_level?:string|null;support_capabilities?:string[]}}|null;
export function canMutateShipment(session:Session,action:'edit'|'delete'):boolean{
 const user=session?.user;if(!user)return false;
 if(user.is_support_mode)return user.support_access_level==='WRITE'&&(user.support_capabilities||[]).includes(action==='edit'?'PUT:shipments.update':'DELETE:shipments.destroy');
 const role=String(user.role?.role_code||'').toUpperCase();if(role==='SUPER_ADMIN')return false;
 return ['MANAGER','COMPANY_MANAGER','COMPANY_ADMIN','COMPANY_OWNER','ADMIN'].includes(role)||(session?.permissions||user.permissions||[]).includes(action==='edit'?'shipments.prepare':'shipments.delete');
}
export function shipmentMutationAllowed(detail:{shipment:{commercial_status:string;purchase_invoice_id?:number|null;sales_invoice_id?:number|null};invoice_links?:unknown[];mutation_policy?:ShipmentMutationPolicy},action:'edit'|'delete'):boolean{
 return detail.shipment.commercial_status!=='INVOICED'&&!detail.shipment.purchase_invoice_id&&!detail.shipment.sales_invoice_id&&!(detail.invoice_links||[]).length&&detail.mutation_policy?.[action==='edit'?'can_edit':'can_delete']===true;
}

export function canInvoiceShipment(session:Session,shipment:{shipment_type:string;commercial_status:string;purchase_invoice_id?:number|null;sales_invoice_id?:number|null},links:unknown[]=[]):boolean{
 const user=session?.user;if(!user||user.is_support_mode||shipment.commercial_status!=="READY"||shipment.purchase_invoice_id||shipment.sales_invoice_id||links.length||!["PURCHASE","SALE"].includes(shipment.shipment_type))return false;
 const role=String(user.role?.role_code||"").toUpperCase();if(role==="SUPER_ADMIN")return false;
 return ["MANAGER","COMPANY_MANAGER","COMPANY_ADMIN","COMPANY_OWNER","ADMIN"].includes(role)||(session?.permissions||user.permissions||[]).includes(shipment.shipment_type==="SALE"?"sales.create":"purchases.create");
}
