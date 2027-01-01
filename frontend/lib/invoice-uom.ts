/** Decimal API values remain strings or numbers; this layer never coerces them to a new economic unit. */
type Value=string|number|null;
type Row={source_pricing_snapshot?:string|null;final_price_state?:string;item_id?:Value;discount_amount?:Value;tax_code_id?:Value;vat_percent?:Value;notes?:string|null;quantity?:Value;unit_code?:string;unit_price?:Value;qty_kg?:Value;qty?:Value;price_unit?:string;uom_version?:string;item_type_snapshot?:string;uom_price_snapshot?:Value;unit_price_per_kg?:Value};
type Item={inventory_quantity_version?:string;item_type?:string};
export const baseItem = (item?: Item):item is Item & {inventory_quantity_version:"BASE_V1"} => item?.inventory_quantity_version === "BASE_V1";
export const baseLine = (line: Row) => line.uom_version === "BASE_V1";
export function operationalInvoiceLine(row: Row, item?: Item) {
  const service = item?.item_type === "SERVICE";
  const shared = { item_id: Number(row.item_id), discount_amount: Number(row.discount_amount || 0), tax_code_id: row.tax_code_id ? Number(row.tax_code_id) : null, vat_percent: row.vat_percent !== "" ? Number(row.vat_percent) : null, notes: row.notes || null };
  if (baseItem(item)) return { ...shared, quantity: String(row.quantity ?? ""), unit_code: row.unit_code, price_unit: "UNIT", unit_price: String(row.unit_price ?? "") };
  return { ...shared, qty_kg: service ? null : Number(row.qty_kg), quantity: service ? Number(row.quantity) : null, unit_code: service ? row.unit_code || "UNIT" : "KG", price_unit: service ? "UNIT" : row.price_unit, unit_price: Number(row.unit_price || 0) };
}
function pricingSnapshot(row:Row):{final_line_discount?:string;final_entered_price?:string;final_price_unit?:string}{
  if(!row.source_pricing_snapshot)return {};
  try{const value:unknown=JSON.parse(row.source_pricing_snapshot);if(typeof value!=="object"||value===null||Array.isArray(value))return {};return {...("final_line_discount"in value&&typeof value.final_line_discount==="string"?{final_line_discount:value.final_line_discount}:{}),...("final_entered_price"in value&&typeof value.final_entered_price==="string"?{final_entered_price:value.final_entered_price}:{}),...("final_price_unit"in value&&typeof value.final_price_unit==="string"?{final_price_unit:value.final_price_unit}:{})};}catch{return {}}
}
export function storedInvoiceLine<T extends Row>(row: T) {
  const service = row.item_type_snapshot === "SERVICE";
  const pricing=pricingSnapshot(row);
  return { ...row, item_id: String(row.item_id), qty_kg: service || baseLine(row) ? "" : String(row.qty_kg ?? Number(row.qty || 0) * 1000), quantity: service || baseLine(row) ? String(row.quantity ?? row.qty ?? 1) : "", unit_code: row.unit_code || "UNIT", price_unit: service || baseLine(row) ? "UNIT" : row.price_unit || "KG", unit_price: row.final_price_state==="MISSING"?"":pricing.final_entered_price??(baseLine(row) ? String(row.uom_price_snapshot) : String(service ? Number(row.unit_price || row.unit_price_per_kg || 0) : (row.price_unit || "KG") === "TON" ? Number(row.unit_price_per_kg || 0) * 1000 : Number(row.unit_price_per_kg || 0))), discount_amount: String(pricing?.final_line_discount??row.discount_amount??0), vat_percent: String(row.vat_percent ?? "") };
}
export const lineQuantityText = (row: Row) => pricingSnapshot(row).final_price_unit==="TON"?`${Number(row.qty_kg??0)/1000} طن`:baseLine(row) || row.item_type_snapshot === "SERVICE" ? `${row.quantity ?? row.qty ?? 0} ${row.unit_code || "وحدة"}` : `${row.qty_kg ?? Number(row.qty || 0) * 1000} كجم`;
export const lineUnitPrice = (row: Row) => pricingSnapshot(row).final_entered_price??(baseLine(row) ? row.uom_price_snapshot : row.item_type_snapshot === "SERVICE" ? row.unit_price ?? row.unit_price_per_kg ?? 0 : row.unit_price_per_kg ?? Number(row.unit_price || 0) / 1000);
