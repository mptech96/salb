"use client";
import {useCallback,useMemo,useSyncExternalStore} from "react";
import {readSession,SESSION_CHANGED_EVENT} from "@/lib/session";
const serverSnapshot=()=>null;
function subscribeLocation(listener:()=>void){window.addEventListener("popstate",listener);window.addEventListener("hashchange",listener);return()=>{window.removeEventListener("popstate",listener);window.removeEventListener("hashchange",listener)}}
/** Browser URL is an external store; the null server snapshot keeps hydration deterministic. */
export function useBrowserLocation(part:"hash"|"search"){
 const snapshot=useCallback(()=>window.location[part],[part]);
 return useSyncExternalStore(subscribeLocation,snapshot,serverSnapshot);
}
function subscribeSession(listener:()=>void){window.addEventListener(SESSION_CHANGED_EVENT,listener);window.addEventListener("storage",listener);return()=>{window.removeEventListener(SESSION_CHANGED_EVENT,listener);window.removeEventListener("storage",listener)}}
function sessionSnapshot(){return JSON.stringify([Boolean(localStorage.getItem("scrap_token")),...['scrap_user','scrap_subscription','scrap_permissions'].map(key=>localStorage.getItem(key))])}
/** Only the presence of a token participates in the revision; no credentials are copied or logged. */
export function useBrowserSession(){const revision=useSyncExternalStore(subscribeSession,sessionSnapshot,serverSnapshot);return useMemo(()=>revision===null?null:readSession(),[revision])}
