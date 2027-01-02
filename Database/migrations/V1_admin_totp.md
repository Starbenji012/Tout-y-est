# TOTP administratif V1

Appliquer après `V1_auth_security_hardening.sql`. Migration additive : aucune ligne utilisateur, session, commande ou journal existant n'est modifiée. `admin_totp` stocke le secret seulement sous forme AEAD et garde l'étape TOTP consommée; `admin_totp_recovery_code` stocke un HMAC-SHA-256 à clé dérivée, sans valeur réversible. Les codes ont 80 bits aléatoires; leur comparaison ne lance pas une série de vérifications bcrypt pour chaque tentative invalide. Les deux tables sont liées à `utilisateur` et supprimées en cascade seulement si un compte est réellement supprimé.

## Configuration

Définir `ADMIN_TOTP_ENCRYPTION_KEY` hors Git et hors base. La valeur est l'encodage Base64 strict de 32 octets aléatoires (par exemple générés avec `random_bytes(32)` puis `base64_encode`). Ne pas utiliser `.env` versionné ni partager cette clé. Les secrets sont chiffrés avec AES-256-GCM via OpenSSL, nonce aléatoire de 96 bits, tag authentifié de 128 bits et identifiant utilisateur comme données associées. Une valeur absente/invalide ou OpenSSL indisponible bloque l'administration avec une erreur de service; aucun mode non-TOTP de secours n'est activé. Prévoir une sauvegarde chiffrée de cette clé, séparée de la sauvegarde SQL. Sa perte rend les secrets TOTP existants inutilisables et nécessite leur réinitialisation contrôlée.

## Politique

OTPHP suit RFC 6238, SHA-1, six chiffres, période de 30 secondes. La tolérance accepte au plus un pas de dérive de part et d'autre; le compteur accepté est stocké sous verrou et une même étape ne peut être réutilisée. La limitation persistante réutilise `auth_rate_limit` et `AUTH_RATE_LIMIT_KEY`; si elle est indisponible, les challenges échouent fermés. Les codes de récupération (10, usage unique) sont montrés une fois, hachés côté serveur et consommés atomiquement.

Un accès administratif combine la session de compte, confirmation du mot de passe et TOTP ou code de récupération. L'autorisation existante conserve son délai glissant de 15 minutes et la ré-authentification sensible de 5 minutes. Cela ne change pas la session boutique. À l'initialisation, un Admin doit configurer son facteur avant toute route Admin. La rotation, la régénération des codes et la réinitialisation Super Admin demandent une confirmation récente et un facteur valide.

La récupération exceptionnelle du Super Admin se fait uniquement en CLI, après vérification d'identité par l'exploitant. Le script accepte l'identifiant comme seul argument non secret et lit le mot de passe courant depuis `stdin` redirigé; il refuse un terminal interactif pour éviter une saisie visible. Il n'utilise plus `ADMIN_TOTP_RECOVERY_PASSWORD`, n'inscrit jamais le mot de passe dans les arguments ou journaux, efface l'ancienne variable héritée de son propre processus et neutralise ses copies mémoire dans un bloc `finally`. La récupération vérifie que le compte ciblé est un Super Admin actif et que son mot de passe courant est valide. Dans une transaction, elle efface le facteur TOTP et les codes de récupération, incrémente les versions de session et d'autorisation Admin et journalise l'origine CLI; elle impose ensuite un nouvel enrôlement. Elle n'ajoute aucun secret universel ni route HTTP de contournement.

### PowerShell (Windows)

À exécuter depuis la racine du projet. Remplacer uniquement l'identifiant par celui du Super Admin à récupérer. La saisie est masquée; le mot de passe est transmis par l'entrée standard, pas dans l'historique, l'environnement ou les arguments du processus.

```powershell
$superAdminId = 1
$phpPath = 'C:\php\php.exe'
$scriptPath = (Join-Path (Get-Location) 'bin/recover-super-admin-totp.php')
$securePassword = Read-Host 'Mot de passe courant du Super Admin' -AsSecureString
$passwordPointer = [IntPtr]::Zero
$passwordCharacters = $null
$passwordBytes = $null
$process = $null
try {
    $passwordPointer = [Runtime.InteropServices.Marshal]::SecureStringToGlobalAllocUnicode($securePassword)
    $passwordCharacters = [char[]]::new($securePassword.Length)
    for ($i = 0; $i -lt $securePassword.Length; $i++) {
        $passwordCharacters[$i] = [char]([Runtime.InteropServices.Marshal]::ReadInt16($passwordPointer, $i * 2) -band 0xFFFF)
    }
    $passwordBytes = [Text.Encoding]::UTF8.GetBytes($passwordCharacters)

    $startInfo = [Diagnostics.ProcessStartInfo]::new()
    $startInfo.FileName = $phpPath
    $startInfo.Arguments = '"' + $scriptPath + '" ' + [string]$superAdminId
    $startInfo.WorkingDirectory = (Get-Location).Path
    $startInfo.UseShellExecute = $false
    $startInfo.RedirectStandardInput = $true
    $process = [Diagnostics.Process]::new()
    $process.StartInfo = $startInfo
    [void]$process.Start()
    $inputStream = $process.StandardInput.BaseStream
    $inputStream.Write($passwordBytes, 0, $passwordBytes.Length)
    $inputStream.WriteByte(10)
    $inputStream.Flush()
    $process.StandardInput.Close()
    $process.WaitForExit()
    if ($process.ExitCode -ne 0) { throw "La récupération a échoué (code $($process.ExitCode))." }
}
finally {
    if ($passwordBytes) { [Array]::Clear($passwordBytes, 0, $passwordBytes.Length) }
    if ($passwordCharacters) { [Array]::Clear($passwordCharacters, 0, $passwordCharacters.Length) }
    if ($passwordPointer -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeGlobalAllocUnicode($passwordPointer) }
    if ($securePassword) { $securePassword.Dispose() }
    if ($process) { $process.Dispose() }
}
```

Si PHP n'est pas dans `C:\php\php.exe`, ajuster seulement `$phpPath` vers l'exécutable PHP approuvé de l'installation.

### Bash (Linux)

Depuis la racine du projet, avec Bash et PHP dans le `PATH` :

```bash
set +x
super_admin_id=1
recovery_password=
trap 'unset recovery_password' EXIT HUP INT TERM
read -r -s -p 'Mot de passe courant du Super Admin: ' recovery_password
printf '\n'
status=0
php bin/recover-super-admin-totp.php "$super_admin_id" <<<"$recovery_password" || status=$?
unset recovery_password
trap - EXIT HUP INT TERM
exit "$status"
```

Dans les deux cas, remplacer `1` par l'identifiant visé, ne pas activer la trace shell (`set -x`) et ne jamais fournir le mot de passe comme argument. En cas de succès, toutes les anciennes sessions sont révoquées; l'accès boutique n'est pas affecté par une nouvelle session, et l'accès Admin exige un nouvel enrôlement TOTP.

Production : HTTPS obligatoire, horloge serveur synchronisée (NTP), sauvegarde hors ligne de la clé de chiffrement et procédure opérateur documentée. Ne pas activer un compte Admin sans que son enrôlement soit terminé.
