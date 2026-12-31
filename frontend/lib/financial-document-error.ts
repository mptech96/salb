import {apiFailure} from "./api-failure";
/** Domain/validation failures are actionable; infrastructure diagnostics never become UI text. */
export function financialDocumentFailure(error:unknown,fallback:string):string{
 const failure=apiFailure(error),status=failure.response?.status;
 if(status&&status>=500)return "تعذر إكمال الطلب في الخادم. تحقق من حالة المستند قبل إعادة المحاولة أو تواصل مع المسؤول.";
 const data=failure.response?.data;
 const details=Object.values(data?.errors||{}).flatMap(value=>typeof value==="string"?[value]:Array.isArray(value)?value.filter((message):message is string=>typeof message==="string"):[]);
 const message=details.join("\n")||data?.message||fallback;
 if(/SQLSTATE\[|(?:Connection|Database|Host):|\bSQL:/i.test(message))return fallback;
 return message;
}
