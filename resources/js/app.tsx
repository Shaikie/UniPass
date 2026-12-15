import '../css/app.css';
import {createInertiaApp} from '@inertiajs/react';
import {LanguageProvider} from './i18n';
import {createRoot} from 'react-dom/client';
import {resolvePageComponent} from 'laravel-vite-plugin/inertia-helpers';
createInertiaApp({resolve: name => resolvePageComponent(`./pages/${name}.tsx`,import.meta.glob('./pages/*.tsx')),setup({el,App,props}){createRoot(el).render(<LanguageProvider><App {...props}/></LanguageProvider>);}});
