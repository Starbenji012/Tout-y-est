<?php
$e=static fn(mixed $v):string=>htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
$old=is_array($old??null)?$old:[];
$flashClass=match($flashType??'success'){'warning'=>'admin-alert--warning','error'=>'admin-alert--error',default=>'admin-alert--success'};
?>
<section class="container admin-security-page" aria-labelledby="administrators-title">
    <header class="admin-page-heading">
        <div>
            <p class="admin-page-heading__eyebrow">Sécurité</p>
            <h1 id="administrators-title">Administrateurs</h1>
            <p>Invitez et gérez les accès administratifs.</p>
        </div>
    </header>
    <?php if(is_string($flash??null)): ?><p class="admin-alert <?= $e($flashClass) ?>" role="status"><?= $e($flash) ?></p><?php endif; ?>
    <?php if(is_string($formError??null)): ?><p class="admin-alert admin-alert--error" role="alert"><?= $e($formError) ?></p><?php endif; ?>

    <section class="admin-security-card" aria-labelledby="invite-title">
        <h2 id="invite-title">Inviter un administrateur</h2>
        <p>Le compte reste inactif jusqu’à l’acceptation du lien à usage unique, valable <?= $e(\App\Services\AdminInvitationPolicy::validityLabel()) ?>.</p>
        <form method="post" action="/admin/administrateurs/inviter" class="admin-security-form" data-admin-invitation-submit>
            <input type="hidden" name="_token" value="<?= $e($csrfToken) ?>">
            <label>Nom<input name="nom" maxlength="100" required autocomplete="family-name" value="<?= $e($old['nom']??'') ?>" placeholder="Nom de famille"></label>
            <label>Prénom<input name="prenom" maxlength="100" required autocomplete="given-name" value="<?= $e($old['prenom']??'') ?>" placeholder="Prénom"></label>
            <label>Adresse e-mail<input type="email" name="email" maxlength="254" required autocomplete="email" value="<?= $e($old['email']??'') ?>" placeholder="nom@exemple.com"></label>
            <button class="btn btn-primary" type="submit" data-loading-text="Création en cours…">Envoyer l’invitation</button>
        </form>
    </section>

    <section class="admin-security-list" aria-labelledby="admin-list-title">
        <div class="admin-security-heading">
            <h2 id="admin-list-title">Comptes administratifs</h2>
            <form method="get" action="/admin/administrateurs" role="search">
                <label class="visually-hidden" for="admin-search">Rechercher un compte</label>
                <input id="admin-search" type="search" name="q" value="<?= $e($query) ?>" maxlength="100" placeholder="Nom ou adresse e-mail">
                <button class="btn btn-secondary" type="submit">Rechercher</button>
            </form>
        </div>
        <?php if(($rows??[])===[]): ?>
            <p class="admin-security-card">Aucun compte ne correspond à cette recherche.</p>
        <?php else: ?>
            <div class="admin-security-table-wrap">
                <table>
                    <thead><tr><th>Administrateur</th><th>Rôle</th><th>Statut</th><th>Invitation</th><th>Créé le (Kinshasa)</th><th>Actions</th></tr></thead>
                    <tbody>
                    <?php foreach($rows as $row): $active=in_array(strtolower((string)$row['statut']),['actif','active'],true); ?>
                        <tr>
                            <td data-label="Administrateur" class="admin-security-identity"><strong><?= $e(trim($row['prenom'].' '.$row['nom'])) ?></strong><small><?= $e($row['email']) ?></small></td>
                            <td data-label="Rôle"><?= $row['role']==='super_admin'?'Super Admin':'Admin' ?></td>
                            <td data-label="Statut"><span class="admin-security-status<?= $active&&empty($row['admin_access_suspended'])?' is-active':'' ?><?= !empty($row['admin_access_suspended'])?' is-warning':'' ?>"><?php if(!$active): ?><?= (int)$row['pending_invitation']===1?'Invitation en attente':((int)$row['invitation_ever_accepted']===1?'Compte utilisateur désactivé':'Inactif') ?><?php elseif(!empty($row['admin_access_suspended'])): ?>Accès Admin suspendus<?php else: ?>Actif<?php endif; ?></span></td>
                            <td data-label="Invitation">
                                <?php if($row['role']==='admin'&&!$active&&(int)$row['pending_invitation']===1): ?>
                                    <?php if($row['invitation_state']==='expired'): ?><span class="admin-security-status is-warning">Lien expiré</span>
                                    <?php elseif($row['invitation_state']==='smtp_failed'): ?><span class="admin-security-status is-warning">Échec d’envoi connu</span>
                                    <?php elseif($row['invitation_state']==='prepared'): ?><span class="admin-security-status is-warning">E-mail non accepté</span>
                                    <?php else: ?><span class="admin-security-status is-active">Message accepté par SMTP</span><?php endif; ?>
                                    <?php if(is_string($row['invitation_expiration_label']??null)): ?><small>Expiration : <?= $e($row['invitation_expiration_label']) ?> (Kinshasa)</small><?php endif; ?>
                                <?php elseif($row['role']==='admin'&&!$active&&(int)$row['invitation_ever_accepted']===1): ?><span class="admin-security-status">Invitation acceptée</span>
                                <?php elseif($row['role']==='admin'&&!$active): ?><span class="admin-security-status">Aucune invitation en attente</span>
                                <?php else: ?><span class="admin-security-muted">—</span><?php endif; ?>
                            </td>
                            <td data-label="Créé le (Kinshasa)"><time><?= $e($row['date_creation_label']) ?></time></td>
                            <td data-label="Actions"><div class="admin-security-actions">
                                <?php if($active): ?>
                                    <details class="admin-security-totp-confirm">
                                        <summary class="btn btn-secondary">Réinitialiser la double authentification</summary>
                                        <div class="admin-security-totp-confirm__panel" role="group" aria-label="Confirmation de la réinitialisation TOTP">
                                            <h3>Confirmer la réinitialisation</h3>
                                            <p>Compte concerné : <strong><?= $e(trim($row['prenom'].' '.$row['nom'])) ?></strong>.</p>
                                            <p>Son application et ses codes de récupération seront invalidés. Il devra configurer un nouveau facteur lors de son prochain accès Admin. Son mot de passe et son accès boutique ne seront pas modifiés.</p>
                                            <form method="post" action="/admin/administrateurs/totp/reinitialiser">
                                                <input type="hidden" name="_token" value="<?= $e($csrfToken) ?>">
                                                <input type="hidden" name="id_utilisateur" value="<?= (int)$row['id_utilisateur'] ?>">
                                                <label for="admin-totp-reset-code-<?= (int)$row['id_utilisateur'] ?>">Votre code Super Admin (application ou récupération)</label>
                                                <input id="admin-totp-reset-code-<?= (int)$row['id_utilisateur'] ?>" name="code" type="text" inputmode="text" autocomplete="one-time-code" autocapitalize="characters" spellcheck="false" maxlength="32" placeholder="Saisissez votre code" required>
                                                <p>Votre confirmation récente du mot de passe est également requise. Un code invalide ou expiré n’exécutera pas l’action.</p>
                                                <div class="admin-security-totp-confirm__actions">
                                                    <button class="btn btn-danger" type="submit">Confirmer la réinitialisation</button>
                                                    <a class="btn btn-secondary" href="/admin/administrateurs<?= is_string($query??null)&&$query!==''?'?q='.rawurlencode($query):'' ?>">Annuler</a>
                                                </div>
                                            </form>
                                        </div>
                                    </details>
                                <?php endif; ?>
                                <?php if((int)$row['id_utilisateur']!==(int)(\App\Core\Session::get('user')['id']??0)): ?>
                                    <?php if(!empty($row['can_suspend_admin_access'])): ?><a class="btn btn-secondary" href="/admin/administrateurs/acces/suspendre?id=<?= (int)$row['id_utilisateur'] ?>">Suspendre les accès Admin</a>
                                    <?php elseif(!empty($row['can_restore_admin_access'])): ?><form method="post" action="/admin/administrateurs/acces/modifier"><input type="hidden" name="_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="id_utilisateur" value="<?= (int)$row['id_utilisateur'] ?>"><input type="hidden" name="action" value="restore"><button class="btn btn-secondary" type="submit">Rétablir les accès Admin</button></form>
                                    <?php elseif(!$active&&(int)$row['invitation_ever_accepted']===1): ?><form method="post" action="/admin/administrateurs/statut"><input type="hidden" name="_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="id_utilisateur" value="<?= (int)$row['id_utilisateur'] ?>"><input type="hidden" name="statut" value="actif"><button class="btn btn-secondary" type="submit">Réactiver le compte</button></form>
                                    <?php else: ?><span class="admin-security-muted">En attente d’acceptation</span><?php endif; ?>
                                    <?php if($active||(int)$row['invitation_ever_accepted']===1): ?><form method="post" action="/admin/administrateurs/sessions/revoquer"><input type="hidden" name="_token" value="<?= $e($csrfToken) ?>"><input type="hidden" name="id_utilisateur" value="<?= (int)$row['id_utilisateur'] ?>"><button class="btn btn-secondary" type="submit">Révoquer les sessions</button></form><?php endif; ?>
                                    <?php if(!empty($row['can_suspend_admin_access'])): ?><a class="btn btn-danger" href="/admin/administrateurs/desactiver?id=<?= (int)$row['id_utilisateur'] ?>">Désactiver le compte</a><?php endif; ?>
                                    <?php if(!empty($row['can_change_email'])): ?><a class="btn btn-secondary" href="/admin/administrateurs/email/modifier?id=<?= (int)$row['id_utilisateur'] ?>">Modifier l’adresse e-mail</a><?php endif; ?>
                                    <?php if(!empty($row['can_send_invitation'])): ?>
                                        <?php if((int)$row['resend_cooldown_remaining']>0): ?><span class="admin-security-muted" aria-disabled="true">Nouvel envoi possible dans <?= (int)$row['resend_cooldown_remaining'] ?> s</span>
                                        <?php else: ?><a class="btn btn-secondary" href="/admin/administrateurs/invitation/renvoyer/confirmer?id=<?= (int)$row['id_utilisateur'] ?>"><?= (int)$row['has_invitation']===1?'Renvoyer l’invitation':'Envoyer une invitation' ?></a><?php endif; ?>
                                    <?php endif; ?>
                                <?php else: ?><span class="admin-security-muted">Compte actuel</span><?php endif; ?>
                            </div></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</section>
