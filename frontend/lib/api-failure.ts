/** Only display-safe documented error fields cross from an untrusted API failure into UI state. */
export type ApiFailure={message?:string;response?:{status?:number;data?:{message?:string;errors?:Record<string,unknown>}}};
function object(value:unknown):value is Record<string,unknown>{return value!==null&&typeof value==="object"&&!Array.isArray(value);}
export function apiFailure(value:unknown):ApiFailure{
 const source=object(value)?value:undefined;
 const response=object(source?.response)?source.response:undefined;
 const data=object(response?.data)?response.data:undefined;
 return {message:typeof source?.message==="string"?source.message:undefined,response:response?{status:typeof response.status==="number"?response.status:undefined,data:data?{message:typeof data.message==="string"?data.message:undefined,errors:object(data.errors)?data.errors:undefined}:undefined}:undefined};
}
/** Laravel registration validation contract: named fields containing string-message arrays. */
export function validationErrors(value:unknown):Record<string,string[]>{
 const result:Record<string,string[]>={};
 for(const [field,messages]of Object.entries(apiFailure(value).response?.data?.errors||{}))if(Array.isArray(messages)&&messages.every((message):message is string=>typeof message==="string"))result[field]=messages;
 return result;
}
