import type {UiNumber} from "./shipment-page-types";
export type DocumentExchangeRate={currency_code:string;rate_to_base:UiNumber;valid_from:string};
/** Stored quote is document currency -> company base. Never carry another currency's quote forward. */
export function documentRate(code:string,base:string|undefined,date:string,rates:DocumentExchangeRate[]=[]):string{
 if(code===base)return "1";
 const quote=rates.filter(row=>row.currency_code===code&&row.valid_from.slice(0,10)<=date&&Number.isFinite(Number(row.rate_to_base))&&Number(row.rate_to_base)>0).sort((a,b)=>b.valid_from.localeCompare(a.valid_from))[0];
 return quote?String(quote.rate_to_base):"";
}
