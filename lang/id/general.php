<?php

declare(strict_types=1);

return [
    'resource_retrieved'    => ':resource berhasil diambil',
    'resource_created'      => ':resource berhasil dibuat',
    'resource_updated'      => ':resource berhasil diperbarui',
    'resource_deleted'      => ':resource berhasil dihapus',
    'resource_restored'     => ':resource berhasil dipulihkan',
    'resource_delete_error' => 'Gagal menghapus :resource',
    'resource_not_found'    => ':resource tidak ditemukan',
    'resource_bulk_action'  => ':resource :action berhasil dilakukan',

    'action_forbidden'         => 'Anda tidak memiliki izin untuk melakukan tindakan ini',
    'self_delete_forbidden'    => 'Anda tidak dapat menghapus akun Anda sendiri',
    'canonical_name_immutable' => 'Nama ini merupakan bagian dari kontrak aplikasi dan tidak dapat diubah.',
    'last_active_super_admin'  => 'Minimal satu super-admin aktif dan terverifikasi harus tersisa.',

    'roles_assigned' => 'Peran berhasil ditetapkan',

    'idempotency_invalid'  => 'Header Idempotency-Key harus berupa UUID v4 yang valid.',
    'idempotency_conflict' => 'Idempotency-Key sudah digunakan dengan body permintaan yang berbeda.',

    'sunset_unavailable' => 'Endpoint ini tidak lagi tersedia dan telah dihentikan.',
];
