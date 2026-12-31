"use client";
import Image from "next/image";
import {useEffect,useState,type CSSProperties} from "react";
import api from "@/app/api";
import {registerPrintAsset,type PrintAsset} from "@/lib/print-branding";
type Props={asset:PrintAsset;version?:string|number;scopeKey?:string|number|null;className?:string;alt:string;enabled?:boolean;style?:CSSProperties;sizing?:"intrinsic"|"width"|"height"|"box"};
/** Each enabled identity owns one authenticated blob and releases it when its scope changes. */
export default function BrandingAssetImage({enabled=true,...props}:Props){
 return enabled?<EnabledAsset key={`${props.scopeKey??""}:${props.asset}:${props.version??""}`} {...props}/>:null;
}
function EnabledAsset({asset,className,alt,style,sizing=asset==="footer_image"?"width":"intrinsic"}:Props){
 const [image,setImage]=useState<{url:string;width:number;height:number}|null>(null);
 useEffect(()=>{
  let active=true,url="";
  const controller=new AbortController();
  let cancelDecode:(()=>void)|undefined;
  const request=api.get(`/company-settings/assets/${asset}`,{responseType:"blob",signal:controller.signal}).then(async response=>{
   if(!active)return;
   url=URL.createObjectURL(response.data);
   const dimensions=await new Promise<{width:number;height:number}|null>(resolve=>{
    const probe=new window.Image();
    const finish=(result:{width:number;height:number}|null)=>{probe.onload=null;probe.onerror=null;cancelDecode=undefined;resolve(result)};
    cancelDecode=()=>{finish(null);probe.src=""};
    probe.onload=()=>finish(probe.naturalWidth>0&&probe.naturalHeight>0?{width:probe.naturalWidth,height:probe.naturalHeight}:null);
    probe.onerror=()=>finish(null);
    probe.src=url;
   });
   if(active&&dimensions)setImage({url,...dimensions});
  }).catch(()=>{if(active)setImage(null)});
  void registerPrintAsset(request);
  return()=>{active=false;controller.abort();cancelDecode?.();if(url)URL.revokeObjectURL(url)};
 },[asset]);
 const automatic:CSSProperties=sizing==="intrinsic"?{width:"auto",height:"auto"}:sizing==="width"?{height:"auto"}:sizing==="height"?{width:"auto"}:{};
 return image?<Image src={image.url} width={image.width} height={image.height} unoptimized loading="eager" className={className} alt={alt} style={{...automatic,...style}}/>:null;
}
