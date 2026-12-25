<?php
\defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Router\Route;

$e = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
?>
<div class="com-moysrv-sms-phone">
    <h1>Подтверждение телефона</h1>
    <p>Добавление номера в защищённый реестр MOYSRV. Это не меняет способ входа в Joomla.</p>

    <?php if (!$this->authenticated) : ?>
        <div class="alert alert-warning">Для добавления и подтверждения телефона сначала войдите в Joomla.</div>
        <a class="btn btn-primary" href="<?= $e(Route::_('index.php?option=com_users&view=login')); ?>">Войти</a>
    <?php else : ?>
        <?php if ($this->registryError !== null) : ?>
            <div class="alert alert-danger"><?= $e($this->registryError); ?></div>
        <?php endif; ?>

        <section class="card mb-4">
            <div class="card-header"><strong>Мои подтверждённые номера</strong></div>
            <div class="card-body">
                <?php if (!$this->phones) : ?>
                    <p class="mb-0">Подтверждённых номеров пока нет.</p>
                <?php else : ?>
                    <ul class="list-group">
                        <?php foreach ($this->phones as $phone) : ?>
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <span><?= $e($phone['phone']); ?></span>
                                <?php if ($phone['primary']) : ?><span class="badge bg-primary">Основной</span><?php else : ?><span class="badge bg-success">Подтверждён</span><?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </div>
        </section>

        <?php if ($this->challengeId !== '') : ?>
            <section class="card">
                <div class="card-header"><strong>Введите код из SMS</strong></div>
                <div class="card-body">
                    <p>Номер: <strong><?= $e($this->challengePhone); ?></strong></p>
                    <form action="<?= $e(Route::_('index.php?option=com_moysrv_sms&task=phone.confirm')); ?>" method="post">
                        <div class="mb-3">
                            <label class="form-label" for="moysrv-sms-code">Шестизначный код</label>
                            <input class="form-control" id="moysrv-sms-code" name="code" type="text"
                                   inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6"
                                   autocomplete="one-time-code" required>
                        </div>
                        <input type="hidden" name="challenge_id" value="<?= $e($this->challengeId); ?>">
                        <?= HTMLHelper::_('form.token'); ?>
                        <button class="btn btn-primary" type="submit">Подтвердить номер</button>
                    </form>
                    <p class="text-muted mt-3 mb-0">Код действует пять минут. После нескольких неверных попыток включается блокировка.</p>
                </div>
            </section>
        <?php else : ?>
            <?php if (count($this->phones) < 5) : ?>
                <section class="card">
                    <div class="card-header"><strong>Добавить номер</strong></div>
                    <div class="card-body">
                        <form action="<?= $e(Route::_('index.php?option=com_moysrv_sms&task=phone.request')); ?>" method="post">
                            <div class="mb-3">
                                <label class="form-label" for="moysrv-sms-phone">Номер телефона</label>
                                <input class="form-control" id="moysrv-sms-phone" name="phone" type="tel"
                                       autocomplete="tel" maxlength="40" placeholder="+79991234567" required>
                            </div>
                            <?= HTMLHelper::_('form.token'); ?>
                            <button class="btn btn-primary" type="submit">Отправить код</button>
                        </form>
                    </div>
                </section>
            <?php else : ?>
                <div class="alert alert-info">Достигнут лимит в пять подтверждённых номеров.</div>
            <?php endif; ?>
        <?php endif; ?>
    <?php endif; ?>
</div>
