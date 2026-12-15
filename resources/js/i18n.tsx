import {createContext, useContext, useEffect, useState, type ReactNode} from 'react';
import {swahili} from './translations';

type Language = 'en' | 'sw';
type Params = Record<string, string | number>;
const preference = 'unipass.language';
export function preferredLanguage(): Language {
  try { return localStorage.getItem(preference) === 'sw' ? 'sw' : 'en'; }
  catch { return 'en'; }
}
type Locale = {language: Language; setLanguage:(value: Language)=>void};
const LocaleContext = createContext<Locale>({language:'en',setLanguage:()=>{}});
export function LanguageProvider({children}: {children:ReactNode}) {
  const [language,setSelectedLanguage] = useState<Language>(preferredLanguage);
  function setLanguage(value:Language) {
    try { localStorage.setItem(preference,value); } catch { /* use current tab state */ }
    setSelectedLanguage(value);
  }
  useEffect(() => {
    document.documentElement.lang = language;
    try { localStorage.setItem(preference,language); } catch { /* use current tab state */ }
  }, [language]);
  return <LocaleContext.Provider value={{language,setLanguage}}>{children}</LocaleContext.Provider>;
}
export function useText() {
  const {language} = useContext(LocaleContext);
  function t(key:string, fallback=key, params:Params={}) {
    const text = language === 'sw' && Object.hasOwn(swahili,key) ? swahili[key] : fallback;
    return text.replace(/\{([a-zA-Z]+)\}/g,(match,name:string)=>Object.hasOwn(params,name) ? String(params[name]) : match);
  }
  return {t,language,status:(value:string)=>t('status.'+value,value.replaceAll('_',' '))};
}
export function LanguageSwitcher() {
  const {language,setLanguage} = useContext(LocaleContext);
  return <label className="inline-flex items-center gap-2 text-sm font-semibold">
    <span>{language === 'sw' ? 'Lugha' : 'Language'}</span>
    <select aria-label={language === 'sw' ? 'Lugha' : 'Language'} value={language} onChange={event=>setLanguage(event.currentTarget.value === 'sw' ? 'sw' : 'en')} className="rounded-lg border border-slate-400 bg-white px-2 py-1 text-slate-900">
      <option value="en" lang="en">English</option>
      <option value="sw" lang="sw">Kiswahili</option>
    </select>
  </label>;
}
