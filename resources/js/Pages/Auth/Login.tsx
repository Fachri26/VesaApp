import AuthLayout from '../../Layouts/AuthLayout';
import { buttonClassName } from '../../Components/Button';

export default function Login() {
    return (
        <AuthLayout>
            <p className="text-sm font-medium leading-5 text-text">Akun admin</p>
            <p className="mt-1.5 text-[13px] leading-5 text-text-muted">
                Gunakan akun Google yang sudah terdaftar di VesaApp.
            </p>
            <a href="/auth/google/redirect" className={buttonClassName('primary', 'mt-6 w-full')}>
                Masuk dengan Google
            </a>
        </AuthLayout>
    );
}
