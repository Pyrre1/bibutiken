</main>
<script src="<?= Security::e(Asset::url('/assets/js/admin-common.js')) ?>"></script>
<?php if (isset($extraScripts)): ?>
    <?php foreach ($extraScripts as $src): ?>
        <script src="<?= Security::e(Asset::url($src)) ?>"></script>
    <?php endforeach; ?>
<?php endif; ?>
</body>
</html>