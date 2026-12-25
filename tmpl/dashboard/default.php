<?php
\defined('_JEXEC') or die;
$report = $this->report;
$state = static fn (bool $ok): string => $ok ? 'OK' : 'Проблема';
?>
<div class="com-moysrv-sms">
 <h1>MOYSRV SMS</h1>
 <p class="text-muted">Состояние компонента, Huawei HiLink и реестр подтверждённых телефонов.</p>
 <div class="row g-3">
  <div class="col-12 col-xl-6"><div class="card h-100"><div class="card-header"><strong>Joomla / PHP</strong></div><div class="card-body">
   <p><strong>База данных: <?= $state((bool) $report['database']['ok']); ?></strong></p>
   <p><?= htmlspecialchars($report['database']['message'], ENT_QUOTES, 'UTF-8'); ?></p>
   <p><strong>PHP <?= htmlspecialchars($report['php']['version'], ENT_QUOTES, 'UTF-8'); ?> — <?= $state((bool) $report['php']['ok']); ?></strong></p>
   <p>OpenSSL: <?= $report['php']['openssl'] ? 'доступен' : 'отсутствует'; ?>; proc_open: <?= $report['php']['proc_open'] ? 'доступен' : 'отключён'; ?></p>
  </div></div></div>
  <div class="col-12 col-xl-6"><div class="card h-100"><div class="card-header"><strong>Huawei HiLink</strong></div><div class="card-body">
   <p><strong>Helper: <?= $state((bool) $report['helper']['ok']); ?></strong></p>
   <p><?= htmlspecialchars($report['helper']['message'], ENT_QUOTES, 'UTF-8'); ?></p>
   <code><?= htmlspecialchars($report['helper']['path'], ENT_QUOTES, 'UTF-8'); ?></code>
   <p class="text-muted mt-3 mb-0">Проверяется наличие файла и право исполнения. Helper не запускается, SMS не отправляется. Связь с модемом и доставка сообщений пока не проверяются.</p>
  </div></div></div>
  <div class="col-12 col-xl-6"><div class="card h-100"><div class="card-header"><strong>Таблицы SMS</strong></div><div class="card-body"><ul class="list-unstyled mb-0">
   <?php foreach (['phones' => 'Телефоны', 'challenges' => 'OTP challenges', 'rate_limits' => 'Ограничения', 'audit' => 'Журнал'] as $key => $label) : ?>
    <li class="d-flex justify-content-between border-bottom py-2"><span><?= $label; ?></span><span><?php if ($report['tables'][$key]['exists']) : ?><span class="badge bg-success">есть</span> <?= $report['tables'][$key]['count'] === null ? '—' : (int) $report['tables'][$key]['count']; ?><?php else : ?><span class="badge bg-danger">нет</span><?php endif; ?></span></li>
   <?php endforeach; ?>
  </ul></div></div></div>
  <div class="col-12 col-xl-6"><div class="card h-100"><div class="card-header"><strong>Криптографический секрет</strong></div><div class="card-body">
   <p><strong><?= $state((bool) $report['crypto']['ok']); ?></strong></p><p><?= htmlspecialchars($report['crypto']['message'], ENT_QUOTES, 'UTF-8'); ?></p>
   <?php if (!empty($report['crypto']['ok'])) : ?><p>Формат: v<?= (int) $report['crypto']['version']; ?>; создан: <?= htmlspecialchars($report['crypto']['created_at'], ENT_QUOTES, 'UTF-8'); ?></p><?php endif; ?>
   <p class="text-muted mb-0">Значение ключа не отображается.</p>
  </div></div></div>
 </div>
 <div class="card mt-4"><div class="card-header"><strong>Реестр телефонов</strong></div><div class="card-body">
 <?php if ($this->phones['error'] !== null) : ?><div class="alert alert-warning"><?= htmlspecialchars($this->phones['error'], ENT_QUOTES, 'UTF-8'); ?></div>
 <?php elseif (!$this->phones['rows']) : ?><p class="text-muted mb-0">Номеров пока нет. Пользователь может добавить и подтвердить свой номер через форму MOYSRV SMS на сайте Joomla.</p>
 <?php else : ?><div class="table-responsive"><table class="table table-striped align-middle">
  <thead><tr><th>ID</th><th>Joomla user ID</th><th>Телефон</th><th>Статус</th><th>Основной</th><th>Добавлен</th></tr></thead><tbody>
  <?php foreach ($this->phones['rows'] as $phone) : ?><tr>
   <td><?= (int) $phone['id']; ?></td><td><?= (int) $phone['user_id']; ?></td><td><?= htmlspecialchars($phone['phone_display'], ENT_QUOTES, 'UTF-8'); ?></td>
   <td><?php if ($phone['decrypt_error']) : ?><span class="badge bg-danger">ошибка шифротекста</span><?php elseif ($phone['verified_at'] !== null) : ?><span class="badge bg-success">подтверждён</span><?php else : ?><span class="badge bg-warning text-dark">не подтверждён</span><?php endif; ?></td>
   <td><?= (int) $phone['is_primary'] === 1 ? 'Да' : 'Нет'; ?></td><td><?= htmlspecialchars((string) $phone['created_at'], ENT_QUOTES, 'UTF-8'); ?></td>
  </tr><?php endforeach; ?>
  </tbody></table></div>
  <p class="text-muted mb-0">Реестр доступен администратору только для просмотра. Пользователи добавляют номера через форму на сайте; вручную пометить номер подтверждённым нельзя.</p><?php endif; ?>
 </div></div>
 <div class="alert alert-secondary mt-3">Эта административная панель не отправляет SMS. Обычный вход Joomla по паролю не меняется.</div>
</div>
