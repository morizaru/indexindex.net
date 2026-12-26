<?php
declare(strict_types=1);

// All form controls are generated from a fixed application-owned definition.
function render_field(string $group, string $key, array $field, array $values, array $errors, array $options = [], ?int $limit = null, ?string $controlName = null, ?string $errorPath = null): void
{
    $id = $group . '-' . $key;
    $errorKey = $errorPath ?? $group . '.' . $key;
    $controlName = $controlName ?? $group . '[' . $key . ']';
    $value = (string) ($values[$group][$key] ?? '');
    $type = $field['type'];
    if (in_array($type, ['date', 'datetime-local'], true) && $value !== '' && \Biyori\parsed_date($value, $type === 'datetime-local') === null) {
        $type = 'text'; // Keep an invalid date visible so it can be corrected.
    }
    ?>
    <div class="form-field">
        <label for="<?= \Biyori\e($id) ?>"><?= \Biyori\e($field['label']) ?><?= !empty($field['required']) ? '（必須）' : '' ?></label>
        <?php if ($type === 'select'): ?>
            <select id="<?= \Biyori\e($id) ?>" name="<?= \Biyori\e($controlName) ?>"<?= isset($errors[$errorKey]) ? ' aria-invalid="true" aria-describedby="' . \Biyori\e($id . '-error') . '"' : '' ?>>
                <?php if (!array_key_exists($value, $options)): ?><option value="<?= \Biyori\e($value) ?>" selected><?= \Biyori\e($value === '' ? '選択してください' : $value . '（選択し直してください）') ?></option><?php endif; ?>
                <?php foreach ($options as $optionValue => $label): ?>
                    <option value="<?= \Biyori\e((string) $optionValue) ?>"<?= $value === (string) $optionValue ? ' selected' : '' ?>><?= \Biyori\e($label) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($type === 'textarea'): ?>
            <textarea id="<?= \Biyori\e($id) ?>" name="<?= \Biyori\e($controlName) ?>"<?= $limit !== null ? ' maxlength="' . \Biyori\e((string) $limit) . '"' : '' ?><?= isset($errors[$errorKey]) ? ' aria-invalid="true" aria-describedby="' . \Biyori\e($id . '-error') . '"' : '' ?>><?= \Biyori\e($value) ?></textarea>
        <?php else: ?>
            <input type="<?= \Biyori\e($type) ?>"<?= $type === 'datetime-local' ? ' step="1"' : '' ?> id="<?= \Biyori\e($id) ?>" name="<?= \Biyori\e($controlName) ?>" value="<?= \Biyori\e($value) ?>"<?= $limit !== null ? ' maxlength="' . \Biyori\e((string) $limit) . '"' : '' ?><?= isset($errors[$errorKey]) ? ' aria-invalid="true" aria-describedby="' . \Biyori\e($id . '-error') . '"' : '' ?>>
        <?php endif; ?>
        <?php if (isset($errors[$errorKey])): ?><p class="field-error" id="<?= \Biyori\e($id . '-error') ?>"><?= \Biyori\e($errors[$errorKey]) ?></p><?php endif; ?>
    </div>
    <?php
}

function render_author(string $index, array $author, array $roles, array $errors, ?int $limit, bool $editing = false): void
{
    ?>
    <div class="author-row">
        <h3>作者 <?= \Biyori\e($index === '__INDEX__' ? '' : (string) ((int) $index + 1)) ?></h3>
        <?php if ($editing): ?><label class="checkbox-label"><input type="checkbox" name="<?= \Biyori\e('authors[' . $index . '][use]') ?>" value="1"<?= ($author['use'] ?? 0) === 1 ? ' checked' : '' ?>>使用する（チェックを外すと関連を解除）</label><?php endif; ?>
        <div class="form-grid">
            <?php foreach (['name' => '作者名', 'role_id' => '役割', 'sort_order' => '表示順'] as $key => $label): ?>
                <?php $id = 'author-' . $index . '-' . $key; $error = $errors['authors.' . $index . '.' . $key] ?? null; ?>
                <div class="form-field">
                    <label for="<?= \Biyori\e($id) ?>"><?= \Biyori\e($label) ?></label>
                    <?php if ($key === 'role_id'): ?>
                        <select id="<?= \Biyori\e($id) ?>" name="<?= \Biyori\e('authors[' . $index . '][' . $key . ']') ?>"<?= $error !== null ? ' aria-invalid="true" aria-describedby="' . \Biyori\e($id . '-error') . '"' : '' ?>>
                            <option value="">選択してください</option>
                            <?php if ($author[$key] !== '' && !in_array((string) $author[$key], array_map('strval', array_column($roles, 'id')), true)): ?><option value="<?= \Biyori\e((string) $author[$key]) ?>" selected><?= \Biyori\e((string) $author[$key] . '（選択し直してください）') ?></option><?php endif; ?>
                            <?php foreach ($roles as $role): ?><option value="<?= \Biyori\e((string) $role['id']) ?>"<?= (string) $role['id'] === (string) $author[$key] ? ' selected' : '' ?>><?= \Biyori\e($role['name']) ?></option><?php endforeach; ?>
                        </select>
                    <?php else: ?>
                        <input type="<?= $key === 'sort_order' && preg_match('/\A[0-9]*\z/', (string) $author[$key]) ? 'number' : 'text' ?>" id="<?= \Biyori\e($id) ?>" name="<?= \Biyori\e('authors[' . $index . '][' . $key . ']') ?>" value="<?= \Biyori\e((string) $author[$key]) ?>"<?= $key === 'sort_order' ? ' min="0" max="4294967295" step="1" data-author-order' : ($limit !== null ? ' maxlength="' . \Biyori\e((string) $limit) . '"' : '') ?><?= $error !== null ? ' aria-invalid="true" aria-describedby="' . \Biyori\e($id . '-error') . '"' : '' ?>>
                    <?php endif; ?>
                    <?php if ($error !== null): ?><p class="field-error" id="<?= \Biyori\e($id . '-error') ?>"><?= \Biyori\e($error) ?></p><?php endif; ?>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php
}

function render_edit_episode(string $index, array $episode, array $errors): void
{
    $group = 'episode-' . $index;
    ?>
    <section class="episode-card">
        <h3>エピソード <?= \Biyori\e($index === '__INDEX__' ? '' : (string) ((int) $index + 1)) ?></h3>
        <p class="form-help"><?= \Biyori\e($episode['id'] === '' ? '新規エピソード（空欄のままなら追加しません）' : 'エピソードID: ' . $episode['id']) ?></p>
        <input type="hidden" name="<?= \Biyori\e('episodes[' . $index . '][id]') ?>" value="<?= \Biyori\e($episode['id']) ?>">
        <?php if (isset($errors['episodes.' . $index . '.id'])): ?><p class="field-error"><?= \Biyori\e($errors['episodes.' . $index . '.id']) ?></p><?php endif; ?>
        <div class="form-grid">
            <?php foreach (\Biyori\registration_fields()['episode'] as $key => $field): ?>
                <?php render_field($group, $key, $field, [$group => $episode], $errors, \Biyori\field_options('episode', $key, []), \Biyori\registration_constraints()['limits']['episode'][$key] ?? null, 'episodes[' . $index . '][' . $key . ']', 'episodes.' . $index . '.' . $key); ?>
            <?php endforeach; ?>
        </div>
        <?php foreach (\Biyori\registration_flags()['episode'] as $key => $label): ?>
            <label class="checkbox-label"><input type="checkbox" name="<?= \Biyori\e('episodes[' . $index . '][' . $key . ']') ?>" value="1"<?= $episode[$key] === 1 ? ' checked' : '' ?><?= $key === 'is_latest' ? ' data-episode-latest' : '' ?>><?= \Biyori\e($label) ?></label>
            <?php if (isset($errors['episodes.' . $index . '.' . $key])): ?><p class="field-error"><?= \Biyori\e($errors['episodes.' . $index . '.' . $key]) ?></p><?php endif; ?>
        <?php endforeach; ?>
    </section>
    <?php
}
