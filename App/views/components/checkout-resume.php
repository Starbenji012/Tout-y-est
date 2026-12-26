<?php
require_once dirname(__DIR__, 2) . '/services/CheckoutContext.php';
$resumeUser = \App\Core\Session::get('user');
$resumeContexts = \App\Services\CheckoutContext::resumable((int) ($resumeUser['id'] ?? 0));
?>
<?php if ($resumeContexts !== []): ?>
<nav class="checkout-resume" aria-label="Reprendre un achat">
    <h2 class="checkout-resume__title">Vos parcours en cours</h2>
    <p class="checkout-resume__note">Le stock et les prix seront revérifiés à la reprise.</p>
    <ul class="checkout-resume__list"><?php foreach ($resumeContexts as $resumeId => $resumeContext): ?>
        <?php $resumeSummary = $resumeContext['resumeSummary'] ?? null; ?>
        <li class="checkout-resume__item">
            <div class="checkout-resume__details">
                <?php if (($resumeContext['origin'] ?? '') === 'buy_now' && is_array($resumeSummary)): ?>
                    <strong><?= htmlspecialchars($resumeSummary['productName'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong>
                    <?php foreach ($resumeSummary['options'] as $resumeOption): ?><span><?= htmlspecialchars($resumeOption['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> : <?= htmlspecialchars($resumeOption['value'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span><?php endforeach; ?>
                    <span>Quantité : <?= (int) $resumeSummary['quantity'] ?></span>
                <?php elseif (($resumeContext['origin'] ?? '') === 'buy_now'): ?>
                    <strong>Achat direct</strong>
                    <span>Quantité : <?= (int) ($resumeContext['selection']['quantity'] ?? 1) ?></span>
                <?php else: ?>
                    <strong>Votre panier</strong>
                <?php endif; ?>
            </div>
            <a class="btn btn-outline checkout-resume__action" href="/checkout?context=<?= htmlspecialchars($resumeId, ENT_QUOTES, 'UTF-8') ?>"><?= ($resumeContext['origin'] ?? '') === 'buy_now' ? 'Reprendre cet achat' : 'Reprendre mon panier' ?></a>
        </li>
    <?php endforeach; ?></ul>
</nav>
<?php endif; ?>
<?php unset($resumeUser, $resumeContexts, $resumeId, $resumeContext, $resumeSummary, $resumeOption); ?>
