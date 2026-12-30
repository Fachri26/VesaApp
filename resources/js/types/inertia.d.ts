export type UserRole = 'admin' | 'developer';

export interface AuthUser {
    id: number;
    name: string;
    email: string;
    role: UserRole;
}

export interface SharedProps {
    auth: {
        user: AuthUser | null;
    };
    nav: {
        reviewCount: number;
        todayScheduleCount: number;
    };
    bot?: {
        health: {
            warning: string | null;
        };
    };
}

export interface PageProps extends SharedProps {
    [key: string]: unknown;
}
