export default function Login() {
    return (
        <main className="flex min-h-screen items-center justify-center bg-slate-50 px-6">
            <section className="w-full max-w-sm rounded-lg bg-white p-6 text-center shadow-sm">
                <h1 className="text-2xl font-semibold text-slate-900">Masuk ke VesaApp</h1>
                <p className="mt-2 text-sm text-slate-600">
                    Gunakan akun Google yang sudah terdaftar sebagai admin.
                </p>
                <a
                    href="/auth/google/redirect"
                    className="mt-6 inline-flex min-h-11 w-full items-center justify-center rounded-md bg-orange-600 px-4 text-sm font-semibold text-white"
                >
                    Masuk dengan Google
                </a>
            </section>
        </main>
    );
}
