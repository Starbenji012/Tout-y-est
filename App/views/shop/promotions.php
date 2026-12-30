<?php

$promotionCampaignSections = is_array($promotionCampaigns ?? null) ? $promotionCampaigns : [];
if ($promotionCampaignSections === []):
    $productSection = [
        'id' => 'promotions-page-title',
        'class' => 'product-section--promotions product-section--shop',
        'context' => 'promotions',
        'products' => [],
        'header' => [
            'headingLevel' => 1,
            'title' => 'Promotions',
            'description' => 'Retrouvez ici les réductions actuellement appliquées aux produits.',
        ],
        'emptyState' => [
            'title' => 'Aucune promotion en cours',
            'text' => 'De nouvelles offres seront proposées prochainement.',
            'action' => ['label' => 'Voir la boutique', 'variant' => 'secondary', 'href' => '/boutique'],
        ],
    ];
    require dirname(__DIR__) . '/components/product-section.php';
else:
    ?>
    <h1 class="visually-hidden" id="promotion-page-title">Promotions</h1>
    <?php
    foreach ($promotionCampaignSections as $promotionCampaignSection):
        $campaignId = (int) ($promotionCampaignSection['id'] ?? 0);
        $campaignName = trim((string) ($promotionCampaignSection['name'] ?? '')) ?: 'Campagne en cours';
        $campaignPercentage = str_replace('.', ',', (string) ($promotionCampaignSection['percentage'] ?? ''));
        $campaignProducts = is_array($promotionCampaignSection['products'] ?? null) ? $promotionCampaignSection['products'] : [];
        if ($campaignId < 1 || $campaignProducts === []) continue;

        $productSection = [
            'id' => 'promotion-campaign-' . $campaignId,
            'class' => 'product-section--promotions product-section--shop product-section--promotion-campaign',
            'context' => 'promotions',
            'products' => $campaignProducts,
            'header' => [
                'headingLevel' => 2,
                'badge' => ['label' => 'Campagne active', 'variant' => 'promotion'],
                'title' => $campaignName,
                'description' => 'Profitez de −' . $campaignPercentage . ' % sur les produits de cette campagne.',
                'countdown' => [
                    'label' => 'Fin dans',
                    'campaignName' => $campaignName,
                    'end' => (string) ($promotionCampaignSection['promotionEndsAtIso'] ?? ''),
                    'serverNow' => (string) ($promotionCampaignSection['promotionServerNowIso'] ?? ''),
                ],
            ],
        ];
        require dirname(__DIR__) . '/components/product-section.php';
    endforeach;
endif;

unset($promotionCampaignSections, $promotionCampaignSection, $campaignId, $campaignName, $campaignPercentage, $campaignProducts, $productSection);
