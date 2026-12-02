<?php

declare(strict_types=1);

require __DIR__ . '/auth.php';

use DomainSolutions\Auth\Session;
use DomainSolutions\ServiceFactory;
use DomainSolutions\Tools\ToolDescriptor;
use DomainSolutions\Tools\ToolResult;
use DomainSolutions\View\View;

$factory = new ServiceFactory($app);
$toolbox = $factory->toolbox();
$result = null;
$runTool = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Session::requireCsrf($_POST['csrf'] ?? null);
    $runTool = (string) ($_POST['tool'] ?? '');
    $params = $_POST['params'] ?? [];
    if (!is_array($params)) {
        $params = [];
    }
    $params = array_map(static fn (mixed $value): string => is_scalar($value) ? trim((string) $value) : '', $params);
    if ($toolbox->has($runTool)) {
        $result = $toolbox->run($runTool, $params);
    } else {
        Session::flash('error', $view->t('tools.unknown'));
    }
}

$view->head($view->t('tools.title'), 'app-page');
$view->nav('tools', $user);
?>
<main class="container">
<?php
$view->pageHeader($view->t('tools.title'), $view->t('tools.subtitle'));
$view->flashes();
?>

<p class="muted"><?= $view->e($view->t('tools.intro')) ?></p>

<?php
function tool_result_panel(ToolResult $result, View $view): void
{
    ?>
    <div class="tool-result">
        <h3><?= $view->e($view->t('tools.result')) ?> <span class="muted mono"><?= $view->e($result->target) ?></span></h3>
        <?php if (!$result->ok()): ?>
            <div class="alert alert-error" role="alert">
                <?= $view->e($view->t('tools.failed')) ?>
                <span class="mono"><?= $view->e((string) ($result->error['code'] ?? '')) ?></span>
                <?= $view->e((string) ($result->error['message'] ?? '')) ?>
            </div>
        <?php endif; ?>
        <p class="field-hint"><?= $view->e($view->t('tools.duration')) ?>: <?= (int) $result->durationMs ?> ms</p>
        <?php if ($result->summary !== []): ?>
            <div class="table-responsive">
                <table>
                    <tbody>
                    <?php foreach ($result->summary as $key => $value): ?>
                        <tr>
                            <th scope="row"><?= $view->e($key) ?></th>
                            <td class="mono"><?= $view->e(tool_result_value($value, $view)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if ($result->records !== []): ?>
            <h4><?= $view->e($view->t('tools.records')) ?></h4>
            <div class="table-responsive">
                <table>
                    <thead>
                        <tr>
                            <th><?= $view->e($view->t('tools.record_name')) ?></th>
                            <th><?= $view->e($view->t('tools.record_type')) ?></th>
                            <th><?= $view->e($view->t('tools.record_ttl')) ?></th>
                            <th><?= $view->e($view->t('tools.record_value')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($result->records as $record): ?>
                        <tr>
                            <td class="mono"><?= $view->e($record['name'] ?? '') ?></td>
                            <td><?= $view->e($record['type'] ?? '') ?></td>
                            <td><?= $view->e($record['ttl'] ?? '-') ?></td>
                            <td class="mono"><?= $view->e($record['value'] ?? '') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
        <?php if ($result->raw !== ''): ?>
            <h4><?= $view->e($view->t('tools.raw')) ?></h4>
            <pre class="tool-output mono"><?= $view->e($result->raw) ?></pre>
        <?php endif; ?>
    </div>
    <?php
}

function tool_result_value(mixed $value, View $view): string
{
    if (is_bool($value)) {
        return $value ? $view->t('common.yes') : $view->t('common.no');
    }
    if ($value === null) {
        return '';
    }
    if (is_scalar($value)) {
        return (string) $value;
    }

    return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}
?>

<?php foreach ($toolbox->descriptors() as $descriptor): ?>
    <?php
    $toolId = $descriptor->id;
    $formatExample = static function (array $example) use ($toolId): string {
        $parts = [];
        foreach ($example as $key => $value) {
            $value = (string) $value;
            $parts[] = preg_match('/\s/', $value) === 1 ? $key . '=' . json_encode($value, JSON_UNESCAPED_SLASHES) : $key . '=' . $value;
        }

        return $toolId . ' ' . implode(' ', $parts);
    };
    ?>
    <section class="card" id="tool-<?= $view->e($toolId) ?>">
        <div class="card-header">
            <h2><?= $view->e($descriptor->title) ?></h2>
            <span class="muted mono"><?= $view->e($descriptor->usage) ?></span>
        </div>
        <p><?= $view->e($descriptor->description) ?></p>
        <form method="post" action="tools.php#tool-<?= $view->e($toolId) ?>" class="grid-form">
            <?= $view->csrfField() ?>
            <input type="hidden" name="tool" value="<?= $view->e($toolId) ?>">
            <?php foreach ($descriptor->params as $name => $spec): ?>
                <?php $fieldId = 'tool-' . $toolId . '-' . $name; ?>
                <div>
                    <label for="<?= $view->e($fieldId) ?>">
                        <?= $view->e((string) $name) ?><?php if (!empty($spec['required'])): ?> <span aria-hidden="true">*</span><?php endif; ?>
                    </label>
                    <?php if (isset($spec['enum']) && is_array($spec['enum'])): ?>
                        <select id="<?= $view->e($fieldId) ?>" name="params[<?= $view->e((string) $name) ?>]">
                            <?php foreach ($spec['enum'] as $option): ?>
                                <option value="<?= $view->e((string) $option) ?>" <?= (string) ($spec['default'] ?? '') === (string) $option ? 'selected' : '' ?>><?= $view->e((string) $option) ?></option>
                            <?php endforeach; ?>
                        </select>
                    <?php elseif ($name === 'payload'): ?>
                        <textarea id="<?= $view->e($fieldId) ?>" name="params[payload]" rows="2" spellcheck="false" placeholder="<?= $view->e((string) ($spec['example'] ?? '')) ?>"></textarea>
                    <?php else: ?>
                        <input
                            id="<?= $view->e($fieldId) ?>"
                            name="params[<?= $view->e((string) $name) ?>]"
                            <?= ($spec['type'] ?? 'string') === 'integer' ? 'type="number" inputmode="numeric"' : 'type="text" autocapitalize="none" spellcheck="false"' ?>
                            value="<?= $view->e((string) ($spec['default'] ?? '')) ?>"
                            placeholder="<?= $view->e((string) ($spec['example'] ?? '')) ?>"
                            <?= !empty($spec['required']) ? 'required' : '' ?>>
                    <?php endif; ?>
                    <p class="field-hint"><?= $view->e((string) ($spec['description'] ?? '')) ?></p>
                </div>
            <?php endforeach; ?>
            <div class="form-actions">
                <button type="submit" class="btn btn-primary"><?= $view->e($view->t('tools.run')) ?></button>
            </div>
        </form>
        <?php if ($descriptor->examples !== []): ?>
            <p class="field-hint">
                <?= $view->e($view->t('tools.examples')) ?>:
                <?php foreach ($descriptor->examples as $example): ?>
                    <span class="mono"><?= $view->e($formatExample($example)) ?></span>
                <?php endforeach; ?>
            </p>
        <?php endif; ?>
        <?php if ($result !== null && $runTool === $toolId): ?>
            <?php tool_result_panel($result, $view); ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

</main>
<?php $view->footer(); ?>
