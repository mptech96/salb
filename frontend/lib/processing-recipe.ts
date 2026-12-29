/** Existing KG stock remains legacy; no counted-to-mass mapping is manufactured. */
type RecipeItem={item_type?:string;base_unit_code:string;track_inventory?:number|string|boolean|null;inventory_quantity_version?:string;uom_units?:{id:string|number;code:string}[]};
export function recipeItems<T extends RecipeItem>(items: T[]): T[] {
  return items.filter(i => (i.item_type || "STOCK") === "STOCK" && Number(i.track_inventory ?? 1) === 1);
}
export function recipeUnits(item?: RecipeItem): {id: string | number; code: string}[] {
  if (!item) return [];
  return item.inventory_quantity_version === "BASE_V1" ? item.uom_units || [] : [{id:"KG",code:"KG"},{id:"TON",code:"TON"}];
}
