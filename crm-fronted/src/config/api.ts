// Vercel uses its same-origin proxy; installed applications use the HTTPS API.
export const API_BASE_URL = import.meta.env.VITE_API_BASE_URL || '/api/v1';
