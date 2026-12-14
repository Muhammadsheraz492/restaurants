import { api } from '@/lib/http';

/**
 * Catalogue/deal photo uploads. The picture goes up on its own and the caller
 * saves the returned PATH as a normal form field, so a create form works before
 * the record exists.
 */
export const UploadApi = {
    /** @returns {Promise<{ path: string, url: string }>} */
    image: (file, folder = 'menu') => {
        const body = new FormData();
        body.append('image', file);
        body.append('folder', folder);

        // Content-Type is left unset on purpose: the browser has to add the
        // multipart boundary itself.
        return api.post('/v1/uploads/image', body).then((r) => r.data.data);
    },
};
