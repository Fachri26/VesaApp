// Peta token VesaApp. Sumber utama Tailwind v4 ada di @theme pada resources/css/app.css;
// berkas ini mencerminkan token yang sama untuk alat bantu dan referensi komponen.
const tokens = {
    colors: {
        background: '#fcfaf7',
        surface: '#ffffff',
        'surface-muted': '#f3f1ee',
        text: '#2f2a26',
        'text-muted': '#6b635b',
        outline: '#e3e0dd',
        'outline-input': '#8a8178',
        primary: '#b84c00',
        'primary-hover': '#963e00',
        'primary-soft': '#fff1e6',
        'on-primary': '#ffffff',
        accent: '#7cc7f0',
        'accent-soft': '#e6f4fd',
        'accent-strong': '#075985',
        highlight: '#fe6e00',
        'success-bg': '#dcfce7',
        'success-fg': '#166534',
        'warning-bg': '#fef9c3',
        'warning-fg': '#854d0e',
        'danger-bg': '#fee2e2',
        'danger-fg': '#991b1b',
        'danger-solid': '#b91c1c',
        'info-bg': '#dbeafe',
        'info-fg': '#1e40af',
        'neutral-bg': '#f3f4f6',
        'neutral-fg': '#374151',
        sidebar: '#2f2a26',
    },
    fontFamily: {
        sans: ['ui-sans-serif', 'system-ui', 'sans-serif'],
        mono: ['ui-monospace', 'Menlo', 'Consolas', 'monospace'],
    },
    borderRadius: {
        control: '8px',
        card: '12px',
        pill: '9999px',
    },
    spacing: {
        xs: '4px',
        sm: '8px',
        md: '12px',
        lg: '16px',
        xl: '24px',
        '2xl': '32px',
    },
    layout: {
        containerMax: '1200px',
        sidebarWidth: '240px',
        headerHeight: '56px',
        touchTarget: '44px',
        breakpointMobile: '768px',
    },
};

export default {
    content: ['./resources/views/**/*.blade.php', './resources/js/**/*.{js,jsx,ts,tsx}'],
    theme: {
        extend: {
            colors: tokens.colors,
            fontFamily: tokens.fontFamily,
            borderRadius: tokens.borderRadius,
            spacing: tokens.spacing,
        },
    },
};

export { tokens };
