<?php
/** @var \App\Core\View $view */
$view->extend('layouts/admin');
?>

<div data-admin-page="password">
  <div class="mc-card" style="max-width:560px;">
    <h2 class="card-title">修改管理员密码</h2>
    <p class="card-sub">新密码长度需在 8 到 128 位之间，且必须同时包含字母和数字。</p>

    <form id="admin-password-form" style="margin-top:16px;">
      <div class="form-field" style="margin-bottom:12px;">
        <label for="pwd-current">当前密码</label>
        <input id="pwd-current" name="currentPassword" type="password" class="mc-input" autocomplete="current-password" required />
      </div>
      <div class="form-field" style="margin-bottom:12px;">
        <label for="pwd-new">新密码</label>
        <input id="pwd-new" name="newPassword" type="password" class="mc-input" autocomplete="new-password" minlength="8" maxlength="128" required />
      </div>
      <div class="form-field" style="margin-bottom:16px;">
        <label for="pwd-confirm">确认新密码</label>
        <input id="pwd-confirm" name="confirmPassword" type="password" class="mc-input" autocomplete="new-password" minlength="8" maxlength="128" required />
      </div>
      <div class="form-actions">
        <button type="submit" class="mc-btn mc-btn-primary">确认修改密码</button>
      </div>
    </form>
  </div>
</div>
