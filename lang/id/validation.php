<?php

declare(strict_types=1);

return [
    'social_provider_invalid'     => 'Penyedia sosial yang dipilih tidak valid.',
    'social_state_invalid'        => 'Status autentikasi sosial tidak valid.',
    'social_state_expired'        => 'Status autentikasi sosial telah kedaluwarsa.',
    'social_account_exists'       => 'Akun sosial ini sudah ditautkan.',
    'social_not_linked'           => 'Akun sosial ini tidak tertaut dengan akun Anda.',
    'avatar_invalid'              => 'Avatar yang dipilih tidak valid.',
    'avatar_unavailable'          => 'Layanan avatar tidak tersedia.',
    'media_unavailable'           => 'Layanan media tidak tersedia.',
    'media_not_image'             => 'Media yang diminta bukan gambar.',
    'media_not_transformable'     => 'Gambar ini tidak dapat ditransformasi.',
    'media_disallowed_extension'  => 'Nama berkas mengandung ekstensi yang tidak diizinkan.',
    'media_not_accepted'          => 'Berkas tidak diterima oleh koleksi media.',
    'media_extension_not_allowed' => 'Ekstensi berkas tidak diizinkan.',
    'media_name_collision'        => 'Nama berkas hasil sudah dipakai.',
    'media_store_failed'          => 'Berkas tidak dapat disimpan.',
    'media_mime_mismatch'         => 'Isi berkas tidak sesuai dengan ekstensinya.',
    'media_dimensions_exceeded'   => 'Dimensi gambar melebihi batas yang diizinkan.',
    'media_malware_detected'      => 'Berkas tidak lolos pemindaian malware.',

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines contain the default error messages used by
    | the validator class. Some of these rules have multiple versions such
    | as the size rules. Feel free to tweak each of these messages here.
    |
    */

    'accepted'        => ':attribute harus diterima.',
    'accepted_if'     => ':attribute harus diterima ketika :other adalah :value.',
    'active_url'      => ':attribute bukan URL yang valid.',
    'after'           => ':attribute harus berupa tanggal setelah :date.',
    'after_or_equal'  => ':attribute harus berupa tanggal setelah atau sama dengan :date.',
    'alpha'           => ':attribute hanya boleh berisi huruf.',
    'alpha_dash'      => ':attribute hanya boleh berisi huruf, angka, tanda hubung, dan garis bawah.',
    'alpha_num'       => ':attribute hanya boleh berisi huruf dan angka.',
    'any_of'          => ':attribute tidak valid.',
    'array'           => ':attribute harus berupa array.',
    'ascii'           => ':attribute hanya boleh berisi karakter alfanumerik byte tunggal dan simbol.',
    'before'          => ':attribute harus berupa tanggal sebelum :date.',
    'before_or_equal' => ':attribute harus berupa tanggal sebelum atau sama dengan :date.',
    'between'         => [
        'array'   => ':attribute harus memiliki antara :min dan :max item.',
        'file'    => ':attribute harus antara :min dan :max kilobyte.',
        'numeric' => ':attribute harus antara :min dan :max.',
        'string'  => ':attribute harus antara :min dan :max karakter.',
    ],
    'boolean'           => ':attribute harus bernilai true atau false.',
    'can'               => ':attribute mengandung nilai yang tidak sah.',
    'confirmed'         => 'Konfirmasi :attribute tidak cocok.',
    'contains'          => ':attribute tidak memiliki nilai yang diperlukan.',
    'current_password'  => 'Kata sandi salah.',
    'date'              => ':attribute bukan tanggal yang valid.',
    'date_equals'       => ':attribute harus berupa tanggal yang sama dengan :date.',
    'date_format'       => ':attribute tidak cocok dengan format :format.',
    'decimal'           => ':attribute harus memiliki :decimal tempat desimal.',
    'declined'          => ':attribute harus ditolak.',
    'declined_if'       => ':attribute harus ditolak ketika :other adalah :value.',
    'different'         => ':attribute dan :other harus berbeda.',
    'digits'            => ':attribute harus :digits digit.',
    'digits_between'    => ':attribute harus antara :min dan :max digit.',
    'dimensions'        => ':attribute memiliki dimensi gambar yang tidak valid.',
    'distinct'          => ':attribute memiliki nilai duplikat.',
    'doesnt_contain'    => ':attribute tidak boleh mengandung salah satu dari berikut: :values.',
    'doesnt_end_with'   => ':attribute tidak boleh diakhiri dengan salah satu dari berikut: :values.',
    'doesnt_start_with' => ':attribute tidak boleh diawali dengan salah satu dari berikut: :values.',
    'email'             => ':attribute harus berupa alamat email yang valid.',
    'encoding'          => ':attribute harus dienkode dalam :encoding.',
    'ends_with'         => ':attribute harus diakhiri dengan salah satu dari berikut: :values.',
    'enum'              => ':attribute yang dipilih tidak valid.',
    'exists'            => ':attribute yang dipilih tidak valid.',
    'extensions'        => ':attribute harus memiliki salah satu ekstensi berikut: :values.',
    'file'              => ':attribute harus berupa berkas.',
    'filled'            => ':attribute harus memiliki nilai.',
    'gt'                => [
        'array'   => ':attribute harus memiliki lebih dari :value item.',
        'file'    => ':attribute harus lebih besar dari :value kilobyte.',
        'numeric' => ':attribute harus lebih besar dari :value.',
        'string'  => ':attribute harus lebih besar dari :value karakter.',
    ],
    'gte' => [
        'array'   => ':attribute harus memiliki :value item atau lebih.',
        'file'    => ':attribute harus lebih besar dari atau sama dengan :value kilobyte.',
        'numeric' => ':attribute harus lebih besar dari atau sama dengan :value.',
        'string'  => ':attribute harus lebih besar dari atau sama dengan :value karakter.',
    ],
    'hex_color'     => ':attribute harus berupa warna heksadesimal yang valid.',
    'image'         => ':attribute harus berupa gambar.',
    'in'            => ':attribute yang dipilih tidak valid.',
    'in_array'      => ':attribute harus ada dalam :other.',
    'in_array_keys' => ':attribute harus mengandung setidaknya satu dari kunci berikut: :values.',
    'integer'       => ':attribute harus berupa bilangan bulat.',
    'ip'            => ':attribute harus berupa alamat IP yang valid.',
    'ipv4'          => ':attribute harus berupa alamat IPv4 yang valid.',
    'ipv6'          => ':attribute harus berupa alamat IPv6 yang valid.',
    'json'          => ':attribute harus berupa string JSON yang valid.',
    'list'          => ':attribute harus berupa daftar.',
    'lowercase'     => ':attribute harus berupa huruf kecil.',
    'lt'            => [
        'array'   => ':attribute harus memiliki kurang dari :value item.',
        'file'    => ':attribute harus kurang dari :value kilobyte.',
        'numeric' => ':attribute harus kurang dari :value.',
        'string'  => ':attribute harus kurang dari :value karakter.',
    ],
    'lte' => [
        'array'   => ':attribute tidak boleh memiliki lebih dari :value item.',
        'file'    => ':attribute harus kurang dari atau sama dengan :value kilobyte.',
        'numeric' => ':attribute harus kurang dari atau sama dengan :value.',
        'string'  => ':attribute harus kurang dari atau sama dengan :value karakter.',
    ],
    'mac_address' => ':attribute harus berupa alamat MAC yang valid.',
    'max'         => [
        'array'   => ':attribute tidak boleh memiliki lebih dari :max item.',
        'file'    => ':attribute tidak boleh lebih besar dari :max kilobyte.',
        'numeric' => ':attribute tidak boleh lebih besar dari :max.',
        'string'  => ':attribute tidak boleh lebih besar dari :max karakter.',
    ],
    'max_digits' => ':attribute tidak boleh memiliki lebih dari :max digit.',
    'mimes'      => ':attribute harus berupa berkas dengan tipe: :values.',
    'mimetypes'  => ':attribute harus berupa berkas dengan tipe: :values.',
    'min'        => [
        'array'   => ':attribute harus memiliki setidaknya :min item.',
        'file'    => ':attribute harus setidaknya :min kilobyte.',
        'numeric' => ':attribute harus setidaknya :min.',
        'string'  => ':attribute harus setidaknya :min karakter.',
    ],
    'min_digits'       => ':attribute harus memiliki setidaknya :min digit.',
    'missing'          => ':attribute harus tidak ada.',
    'missing_if'       => ':attribute harus tidak ada ketika :other adalah :value.',
    'missing_unless'   => ':attribute harus tidak ada kecuali :other adalah :value.',
    'missing_with'     => ':attribute harus tidak ada ketika :values ada.',
    'missing_with_all' => ':attribute harus tidak ada ketika :values ada.',
    'multiple_of'      => ':attribute harus merupakan kelipatan dari :value.',
    'not_in'           => ':attribute yang dipilih tidak valid.',
    'not_regex'        => 'Format :attribute tidak valid.',
    'numeric'          => ':attribute harus berupa angka.',
    'password'         => [
        'letters'       => ':attribute harus mengandung setidaknya satu huruf.',
        'mixed'         => ':attribute harus mengandung setidaknya satu huruf besar dan satu huruf kecil.',
        'numbers'       => ':attribute harus mengandung setidaknya satu angka.',
        'symbols'       => ':attribute harus mengandung setidaknya satu simbol.',
        'uncompromised' => ':attribute yang diberikan telah muncul dalam kebocoran data. Silakan pilih :attribute yang berbeda.',
    ],
    'present'                => ':attribute harus ada.',
    'present_if'             => ':attribute harus ada ketika :other adalah :value.',
    'present_unless'         => ':attribute harus ada kecuali :other adalah :value.',
    'present_with'           => ':attribute harus ada ketika :values ada.',
    'present_with_all'       => ':attribute harus ada ketika :values ada.',
    'prohibited'             => ':attribute tidak diizinkan.',
    'prohibited_if'          => ':attribute tidak diizinkan ketika :other adalah :value.',
    'prohibited_if_accepted' => ':attribute tidak diizinkan ketika :other diterima.',
    'prohibited_if_declined' => ':attribute tidak diizinkan ketika :other ditolak.',
    'prohibited_unless'      => ':attribute tidak diizinkan kecuali :other ada dalam :values.',
    'prohibits'              => ':attribute melarang :other untuk ada.',
    'regex'                  => 'Format :attribute tidak valid.',
    'required'               => ':attribute wajib diisi.',
    'required_array_keys'    => ':attribute harus berisi entri untuk: :values.',
    'required_if'            => ':attribute wajib diisi ketika :other adalah :value.',
    'required_if_accepted'   => ':attribute wajib diisi ketika :other diterima.',
    'required_if_declined'   => ':attribute wajib diisi ketika :other ditolak.',
    'required_unless'        => ':attribute wajib diisi kecuali :other ada dalam :values.',
    'required_with'          => ':attribute wajib diisi ketika :values ada.',
    'required_with_all'      => ':attribute wajib diisi ketika :values ada.',
    'required_without'       => ':attribute wajib diisi ketika :values tidak ada.',
    'required_without_all'   => ':attribute wajib diisi ketika tidak ada :values yang ada.',
    'same'                   => ':attribute harus cocok dengan :other.',
    'size'                   => [
        'array'   => ':attribute harus berisi :size item.',
        'file'    => ':attribute harus :size kilobyte.',
        'numeric' => ':attribute harus :size.',
        'string'  => ':attribute harus :size karakter.',
    ],
    'starts_with' => ':attribute harus diawali dengan salah satu dari berikut: :values.',
    'string'      => ':attribute harus berupa string.',
    'timezone'    => ':attribute harus berupa zona waktu yang valid.',
    'unique'      => ':attribute sudah ada.',
    'uploaded'    => ':attribute gagal diunggah.',
    'uppercase'   => ':attribute harus berupa huruf kapital.',
    'url'         => ':attribute harus berupa URL yang valid.',
    'ulid'        => ':attribute harus berupa ULID yang valid.',
    'uuid'        => ':attribute harus berupa UUID yang valid.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Here you may specify custom validation messages for attributes using the
    | convention "attribute.rule" to name the lines. This makes it quick to
    | specify a specific custom language line for a given attribute rule.
    |
    */

    'custom' => [
        'attribute-name' => [
            'rule-name' => 'custom-message',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | The following language lines are used to swap our attribute placeholder
    | with something more reader friendly such as "E-Mail Address" instead
    | of "email". This simply helps us make our message more expressive.
    |
    */

    'attributes' => [],

];
