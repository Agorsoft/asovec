# Retirada de AVP

Solo en instalaciones ya actualizadas a la versión 1.6.1 y sin restauraciones pendientes. Estos archivos son restos inertes de AVP; eliminar del repositorio y de instalaciones experimentales tras verificar la actualización. No eliminar datos privados, copias, historiales ni otros archivos.

```bash
rm -f -- app/Http/Controllers/PortableBackupController.php app/Services/PortableBackupCipher.php app/Services/PortableBackup.php app/Console/Commands/ImportPortableBackup.php app/Console/Commands/ExportPortableBackup.php resources/views/filament/pages/portable-backup-result.blade.php tests/Support/portable-backup-simulation.php
php artisan optimize:clear
```

Se mantiene el reconocimiento de nombres AVP en el historial y el rechazo explícito de operaciones antiguas por seguridad. No se elimina ninguna copia AVP del disco.
