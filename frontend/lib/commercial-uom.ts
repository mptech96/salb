import type {SessionUser} from "./session";
type Value=string|number|null;
type Row={quantity?:Value;unit_code?:string;unit_price?:Value;qty_kg?:Value;base_quantity?:Value;uom_mapping_id?:Value;uom_version?:string;base_uom_id_snapshot?:Value;uom_factor_snapshot?:Value;uom_price_snapshot?:Value;_captured_line_id?:Value};

export function commercialSupportAction(user: Pick<SessionUser,"is_support_mode"|"support_access_level"|"support_capabilities"> | undefined, base: string, action: string): boolean {
  if (!user?.is_support_mode || user.support_access_level !== "WRITE") return false;
  const route = base.replace(/^\//, "");
  const paths: Record<string, string> = { create: `POST:api/${route}`, update: `PUT:api/${route}/{id}`,
    send: `POST:api/${route}/{id}/send`, accept: `POST:api/${route}/{id}/accept`,
    approve: `POST:api/${route}/{id}/approve`, cancel: `POST:api/${route}/{id}/cancel`,
    convert: `POST:api/${route}/{id}/convert-to-invoice` };
  return !!paths[action] && (user.support_capabilities || []).includes(paths[action]);
}

export function commercialLinePayload<T extends Row>(row: T, item?: {inventory_quantity_version?:string}) {
  if (item?.inventory_quantity_version !== "BASE_V1") {
    const qty = Number(row.quantity);
    return { ...row, qty_kg: row.unit_code === "KG" ? qty : qty * 1000 };
  }
  const entered={...row};
  // Discard server-owned historical snapshots, preserving every other entered field.
  delete entered.qty_kg;delete entered.base_quantity;delete entered.uom_mapping_id;delete entered.uom_version;
  delete entered.base_uom_id_snapshot;delete entered.uom_factor_snapshot;delete entered.uom_price_snapshot;delete entered._captured_line_id;
  return { ...entered, quantity: String(row.quantity), unit_price: String(row.unit_price), price_unit: "UNIT" };
}
