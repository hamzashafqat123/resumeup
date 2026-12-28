<?php

// Laravel's storage is not used. This only takes its download routes away.
return ['disks' => ['local' => ['driver' => 'local', 'root' => storage_path('app'), 'serve' => false]]];
