<?php

/*
 * This file is part of the UX SDC Bundle
 *
 * (c) Jozef Môstka <https://github.com/tito10047/ux-sdc>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

?>
<?php if (null !== $css_layer): ?>
@layer <?= $css_layer ?> {
    .<?= $css_class ?> {
        /* Loaded only on the pages that render <?= $component_name ?>. */
    }
}
<?php else: ?>
.<?= $css_class ?> {
    /* Loaded only on the pages that render <?= $component_name ?>. */
}
<?php endif; ?>
