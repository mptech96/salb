import type {recipeUnits} from "./processing-recipe";
import type {UiId,UiNumber} from "./shipment-page-types";
export type ProcessingCost={cost_type:string;source_reference:string;amount:string;currency_code:string;exchange_rate:string;payment_status:string;financial_account_id:string};
export type RecipeCurrency={currency_code:string;is_base?:UiNumber|boolean};
export type RecipeMeta={branches:{id:number;branch_name:string}[];items:(NonNullable<Parameters<typeof recipeUnits>[0]>&{id:number;item_code:string;item_name:string})[];currencies?:RecipeCurrency[]};
export type RecipeRow={id:number;recipe_code:string;revision:number;status:string;definition:{operation_type:string;yield_notes:string;from:{item_id:UiId;quantity:UiNumber;unit_code:string}[];to:{item_id:UiId;quantity:UiNumber;unit_code:string}[]}};
