import {createContext, useContext, useEffect, useState, type ReactNode} from 'react';
import {swahili} from './translations';

type Language = 'en' | 'sw';
type Params = Record<string, string | number>;
const preference = 'unipass.language';
export function preferredLanguage(): Language {
  try {
    const selected = localStorage.getItem(preference);
    if (selected === 'en' || selected === 'sw') return selected;
  } catch { /* use same-site display preference */ }
  return document.cookie.split('; ').includes('unipass_language=sw') ? 'sw' : 'en';
}
function persistLanguage(language: Language) {
  try { localStorage.setItem(preference, language); } catch { /* use current tab state */ }
  const secure = location.protocol === 'https:' ? '; Secure' : '';
  document.cookie = `unipass_language=${language}; Path=/; Max-Age=31536000; SameSite=Lax${secure}`;
}
type Locale = {language: Language; setLanguage:(value: Language)=>void};
const LocaleContext = createContext<Locale>({language:'en',setLanguage:()=>{}});
export function LanguageProvider({children}: {children:ReactNode}) {
  const [language,setSelectedLanguage] = useState<Language>(preferredLanguage);
  function setLanguage(value:Language) {
    persistLanguage(value);
    setSelectedLanguage(value);
  }
  useEffect(() => {
    document.documentElement.lang = language;
    persistLanguage(language);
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
