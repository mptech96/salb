type ApiObject = Record<string, unknown>;

function object(value: unknown): value is ApiObject {
  return value !== null && typeof value === "object" && !Array.isArray(value);
}

export type ExpenseMetaRow={id?:string|number;default_scope?:string|null;branch_id?:string|number|null;is_active?:string|number|boolean|null;account_type?:string|null;currency_code?:string|null;currency_name?:string|null;branch_name?:string|null;type_name?:string|null;shipment_number?:string|null;plate_number?:string|null;car_number?:string|null;invoice_number?:string|null;driver_name?:string|null;worker_name?:string|null;account_name?:string|null;account_code?:string|null};
const labelFields=["default_scope","account_type","currency_code","currency_name","branch_name","type_name","shipment_number","plate_number","car_number","invoice_number","driver_name","worker_name","account_name","account_code"] as const;
function lookupRow(value:ApiObject):value is ApiObject&ExpenseMetaRow{return labelFields.every(key=>value[key]===undefined||value[key]===null||typeof value[key]==="string")&&(value.id===undefined||typeof value.id==="string"||typeof value.id==="number")&&(value.branch_id===undefined||value.branch_id===null||typeof value.branch_id==="string"||typeof value.branch_id==="number")&&(value.is_active===undefined||value.is_active===null||["string","number","boolean"].includes(typeof value.is_active))}
/** Never turn a failed API response or malformed collection into an empty list. */
export function expenseMetaArray(value: unknown, field: string): ExpenseMetaRow[] {
  if (object(value) && value.status === false) {
    throw new Error(typeof value.message === "string" ? value.message : `تعذر تحميل ${field}.`);
  }
  const rows = Array.isArray(value) ? value : object(value) ? value.data : undefined;
  if (!Array.isArray(rows) || !rows.every(object)||!rows.every(lookupRow)) {
    throw new Error(`استجابة ${field} غير صالحة؛ يجب أن تحتوي قائمة بيانات.`);
  }
  if (object(value) && typeof value.total === "number" && value.total > rows.length) {
    throw new Error(`قائمة ${field} غير مكتملة؛ يلزم تحديث بيانات الاختيار في الخادم.`);
  }
  return rows;
}

export function normalizeExpenseMeta(response: unknown) {
  if (!object(response) || response.status !== true || !object(response.data)) {
    throw new Error(object(response) && typeof response.message === "string"
      ? response.message : "استجابة بيانات المصروفات غير صالحة.");
  }
  const data = response.data;
  return {
    ...data,
    base_currency: typeof data.base_currency === "string" ? data.base_currency : "",
    scoped_branch_id: data.scoped_branch_id,
    branches: expenseMetaArray(data.branches, "الفروع"),
    types: expenseMetaArray(data.types, "أنواع المصروفات"),
    shipments: expenseMetaArray(data.shipments, "الشحنات"),
    cars: expenseMetaArray(data.cars, "السيارات"),
    purchases: expenseMetaArray(data.purchases, "المشتريات"),
    sales: expenseMetaArray(data.sales, "المبيعات"),
    drivers: expenseMetaArray(data.drivers, "السائقين"),
    workers: expenseMetaArray(data.workers, "العاملين"),
    currencies: expenseMetaArray(data.currencies, "العملات"),
    financial_accounts: expenseMetaArray(data.financial_accounts, "الحسابات المالية"),
  };
}

export function expensePaymentAccounts(value: unknown, branch: string) {
  return expenseMetaArray(value, "الحسابات المالية").filter((account) =>
    (!account.branch_id || String(account.branch_id) === branch) && Number(account.is_active) === 1,
  );
}
