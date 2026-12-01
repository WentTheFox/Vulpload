<?php

return [
    'in-use' => 'Ezt a domaint mappák vagy fájlok használják, ezért nem távolítható el. Előbb helyezd át őket másik domainre.',
    'mail-subject' => 'A(z) :host nem működik a Vulploadon',
    'mail-greeting' => 'Szia :name!',
    'mail-intro' => 'A(z) :host egyéni domain :count ellenőrzés óta egymás után nem éri el a Vulploadot.',
    'mail-effect' => 'A domainre a feltöltés szünetel, amíg újra nem működik. A meglévő megosztási hivatkozások és fájlok továbbra is kiszolgálásra kerülnek.',
    'mail-action' => 'A Domainek oldal megnyitása',
    'mail-outro' => 'Óránként újra ellenőrizzük. Amint a domain működik, a feltöltés magától újraindul, és ugyanerről a hibáról nem küldünk újabb e-mailt.',
    'check-running' => 'Ennek a domainnek az ellenőrzése már folyamatban van. Próbáld újra egy pillanat múlva.',
    'cloudflare-not-configured' => 'Előbb mentsd el a Cloudflare zóna azonosítóját és az API-tokent.',
];
