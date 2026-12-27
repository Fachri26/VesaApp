import { createInertiaApp } from '@inertiajs/react';
import { createRoot } from 'react-dom/client';
import '@fontsource-variable/plus-jakarta-sans';
import '../css/app.css';
import MotionProvider from './Components/MotionProvider';

createInertiaApp({
    title: (title) => (title ? `${title} - VesaApp` : 'VesaApp'),
    resolve: (name) => {
        const pages = import.meta.glob('./Pages/**/*.{jsx,tsx}', { eager: true });

        return pages[`./Pages/${name}.tsx`] ?? pages[`./Pages/${name}.jsx`];
    },
    setup({ el, App, props }) {
        createRoot(el).render(
            <MotionProvider>
                <App {...props} />
            </MotionProvider>,
        );
    },
});
