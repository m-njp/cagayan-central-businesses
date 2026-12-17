<?php

use Illuminate\Support\Facades\File;

test('the built assets do not contain the login path', function () {
    $assets = public_path('build/assets');

    if (! File::isDirectory($assets)) {
        $this->markTestSkipped('No production build. Run npm run build first.');
    }

    $path = config('cagayan.admin.login_path');

    foreach (File::allFiles($assets) as $file) {
        expect(str_contains($file->getContents(), $path))
            ->toBeFalse("The login path appears in {$file->getFilename()}");
    }
});
