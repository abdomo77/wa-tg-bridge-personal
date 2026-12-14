import axios, { AxiosError } from 'axios';

/** Same-origin SPA: Sanctum session cookie + XSRF-TOKEN header (CSRF protection). */
export const api = axios.create({
    baseURL: '/api',
    withCredentials: true,
    withXSRFToken: true,
    headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
});

let csrfReady = false;
export async function ensureCsrf(): Promise<void> {
    if (!csrfReady) {
        await axios.get('/sanctum/csrf-cookie', { withCredentials: true });
        csrfReady = true;
    }
}

api.interceptors.request.use(async (config) => {
    if (config.method && config.method !== 'get') await ensureCsrf();
    return config;
});

api.interceptors.response.use(undefined, (error: AxiosError) => {
    if (error.response?.status === 401 && !location.pathname.startsWith('/login')) {
        location.href = '/login';
    }
    if (error.response?.status === 419) csrfReady = false;
    return Promise.reject(error);
});

/** Human readable error from a Laravel response. */
export function errorMessage(e: unknown, fallback = 'Something went wrong'): string {
    const err = e as AxiosError<{ message?: string; errors?: Record<string, string[]> }>;
    const data = err?.response?.data;
    if (data?.errors) return Object.values(data.errors)[0]?.[0] ?? fallback;
    return data?.message || fallback;
}

export function fieldErrors(e: unknown): Record<string, string> {
    const errs = (e as AxiosError<{ errors?: Record<string, string[]> }>)?.response?.data?.errors ?? {};
    return Object.fromEntries(Object.entries(errs).map(([k, v]) => [k, v[0]]));
}
