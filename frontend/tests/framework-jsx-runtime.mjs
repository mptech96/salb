import * as runtime from "react/jsx-runtime";
/** Standalone TS tests do not run Next's styled-jsx transform. Consume only its documented style markers. */
export const frameworkJsxRuntime={...runtime};
for(const key of ["jsx","jsxs"])frameworkJsxRuntime[key]=(type,props,id)=>{
 if(type!=="style")return runtime[key](type,props,id);
 const clean={...props};delete clean.jsx;delete clean.global;
 return runtime[key](type,clean,id);
};
