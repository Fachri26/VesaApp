import AuthLayout from '../../Layouts/AuthLayout';

export default function Login() {
    return (
        <AuthLayout>
            <h1 className="text-section-title text-text">Masuk</h1>
            <p className="mt-1 text-sm text-text-muted">Gunakan akun Google yang sudah terdaftar sebagai admin.</p>
            <a
                href="/auth/google/redirect"
                className="mt-6 inline-flex min-h-[44px] w-full items-center justify-center rounded-control bg-primary px-4 text-label text-on-primary transition-colors duration-150 hover:bg-primary-hover"
            >
                Masuk dengan Google
            </a>
        </AuthLayout>
    );
}
