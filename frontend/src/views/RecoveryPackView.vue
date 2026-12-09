<script setup>
import { onMounted, ref } from 'vue'
import api from '../api/axios'

const estimate = ref(null)
const packs = ref([])
const settings = ref({
  owner_email: '',
  send_time: '22:00',
  pack_password: '',
  pack_password_configured: false,
})
const loading = ref(true)
const saving = ref(false)
const workingAction = ref('')
const errorMessage = ref('')
const successMessage = ref('')

const readError = (error, fallback) => {
  const validationErrors = error.response?.data?.errors
  const firstValidationError = validationErrors ? Object.values(validationErrors).flat()[0] : null
  return firstValidationError || error.response?.data?.message || fallback
}

const loadData = async () => {
  const [estimateResponse, packsResponse, settingsResponse] = await Promise.all([
    api.get('/recovery-packs/estimate'),
    api.get('/recovery-packs'),
    api.get('/settings/recovery'),
  ])

  estimate.value = estimateResponse.data
  packs.value = packsResponse.data
  settings.value.owner_email = settingsResponse.data.owner_email || ''
  settings.value.send_time = settingsResponse.data.send_time || '22:00'
  settings.value.pack_password_configured = settingsResponse.data.pack_password_configured
}

const refresh = async () => {
  loading.value = true
  errorMessage.value = ''

  try {
    await loadData()
  } catch (error) {
    errorMessage.value = readError(error, 'Could not load Recovery Pack details.')
  } finally {
    loading.value = false
  }
}

const generatePack = async (sendEmail) => {
  workingAction.value = sendEmail ? 'email' : 'generate'
  errorMessage.value = ''
  successMessage.value = ''

  try {
    const { data: pack } = await api.post('/recovery-packs/generate', { send_email: sendEmail })
    await loadData()

    if (pack.status === 'failed') {
      errorMessage.value = pack.error_message || 'The pack was created, but the email could not be sent.'
      return
    }

    successMessage.value = sendEmail
      ? 'Recovery Pack created. The email provider accepted the message for delivery.'
      : 'Recovery Pack created. Download it from your pack history.'
  } catch (error) {
    errorMessage.value = readError(error, 'Could not generate the Recovery Pack.')
  } finally {
    workingAction.value = ''
  }
}

const retryEmail = async (id) => {
  workingAction.value = `retry-${id}`
  errorMessage.value = ''
  successMessage.value = ''

  try {
    const { data: pack } = await api.post(`/recovery-packs/${id}/retry-email`)
    await loadData()

    if (pack.status === 'failed') {
      errorMessage.value = pack.error_message || 'The email could not be sent.'
      return
    }

    successMessage.value = 'The email provider accepted the message for delivery.'
  } catch (error) {
    errorMessage.value = readError(error, 'Could not retry the email.')
  } finally {
    workingAction.value = ''
  }
}

const downloadPack = async (pack) => {
  workingAction.value = `download-${pack.id}`
  errorMessage.value = ''

  try {
    const { data } = await api.get(`/recovery-packs/${pack.id}/download`, { responseType: 'blob' })
    const url = URL.createObjectURL(data)
    const link = document.createElement('a')
    link.href = url
    link.download = pack.file_ref.split('/').pop()
    link.click()
    setTimeout(() => URL.revokeObjectURL(url), 1000)
  } catch (error) {
    errorMessage.value = readError(error, 'Could not download this Recovery Pack.')
  } finally {
    workingAction.value = ''
  }
}

const saveSettings = async () => {
  if (!settings.value.pack_password_configured && !settings.value.pack_password) {
    errorMessage.value = 'Set a ZIP password before saving Recovery Pack settings.'
    return
  }

  saving.value = true
  errorMessage.value = ''
  successMessage.value = ''

  try {
    await api.put('/settings/recovery', {
      owner_email: settings.value.owner_email,
      send_time: settings.value.send_time,
      pack_password: settings.value.pack_password,
    })
    settings.value.pack_password = ''
    settings.value.pack_password_configured = true
    successMessage.value = 'Recovery Pack settings saved.'
  } catch (error) {
    errorMessage.value = readError(error, 'Could not save Recovery Pack settings.')
  } finally {
    saving.value = false
  }
}

const formatCurrency = (amount) => `₱${Number(amount || 0).toLocaleString('en-PH')}`
const formatDate = (date) => new Date(date).toLocaleString()
const formatSize = (bytes) => `${(Number(bytes || 0) / 1024).toFixed(1)} KB`

onMounted(refresh)
</script>

<template>
  <main class="recovery-page">
    <header class="page-heading">
      <div>
        <p class="eyebrow">BACKUP & CONTINUITY</p>
        <h1>Recovery Pack</h1>
        <p class="page-description">
          Create an encrypted snapshot of your shop data and keep a copy somewhere safe.
        </p>
      </div>
      <button class="refresh-button" :disabled="loading || !!workingAction" @click="refresh">
        {{ loading ? 'Refreshing…' : 'Refresh' }}
      </button>
    </header>

    <div v-if="errorMessage" class="notice notice-error" role="alert">
      <strong>Something needs attention</strong>
      <span>{{ errorMessage }}</span>
    </div>
    <div v-if="successMessage" class="notice notice-success" role="status">
      {{ successMessage }}
    </div>

    <div v-if="loading && !estimate" class="loading-card card">Loading Recovery Pack details…</div>

    <template v-else-if="estimate">
      <section class="overview-grid">
        <article class="estimate-card">
          <div class="estimate-copy">
            <p class="eyebrow">ESTIMATED REBUILD COST</p>
            <h2>{{ formatCurrency(estimate.rebuild_estimate) }}</h2>
            <p>Equipment and current stock</p>
          </div>
          <div class="estimate-mark" aria-hidden="true">R</div>
          <p v-if="estimate.unvalued_items?.length" class="unvalued-note">
            Items without a recorded value are excluded: {{ estimate.unvalued_items.join(', ') }}
          </p>
        </article>

        <section class="card settings-card">
          <div class="section-heading">
            <div>
              <p class="eyebrow">DELIVERY & ENCRYPTION</p>
              <h2>Recovery settings</h2>
            </div>
            <span :class="['password-state', settings.pack_password_configured ? 'is-ready' : 'is-needed']">
              {{ settings.pack_password_configured ? 'Password set' : 'Password needed' }}
            </span>
          </div>

          <form class="settings-form" @submit.prevent="saveSettings">
            <label>
              <span>Owner email</span>
              <input v-model.trim="settings.owner_email" type="email" placeholder="name@example.com" required />
            </label>

            <label>
              <span>Daily send time</span>
              <input v-model="settings.send_time" type="time" required />
            </label>

            <label>
              <span>ZIP password</span>
              <input
                v-model="settings.pack_password"
                type="password"
                minlength="4"
                :placeholder="settings.pack_password_configured ? 'Leave blank to keep current password' : 'Create a password (4+ characters)'"
                :required="!settings.pack_password_configured"
                autocomplete="new-password"
              />
              <small>
                {{ settings.pack_password_configured
                  ? 'Only enter a new password if you want to change it.'
                  : 'You will need this password to open the downloaded ZIP.' }}
              </small>
            </label>

            <button class="save-button" type="submit" :disabled="saving || !!workingAction">
              {{ saving ? 'Saving…' : 'Save settings' }}
            </button>
          </form>
        </section>
      </section>

      <section class="card create-card">
        <div class="create-copy">
          <p class="eyebrow">CREATE A NEW COPY</p>
          <h2>Your Recovery Pack</h2>
          <p>Keep the ZIP password somewhere safe and separate from the pack.</p>
        </div>
        <div class="create-actions">
          <button
            class="primary-button"
            :disabled="!!workingAction || saving"
            @click="generatePack(true)"
          >
            {{ workingAction === 'email' ? 'Creating & emailing…' : 'Generate & email owner' }}
          </button>
          <button
            class="secondary-button"
            :disabled="!!workingAction || saving"
            @click="generatePack(false)"
          >
            {{ workingAction === 'generate' ? 'Creating ZIP…' : 'Generate ZIP only' }}
          </button>
        </div>
      </section>

      <section class="history-section">
        <div class="section-heading history-heading">
          <div>
            <p class="eyebrow">YOUR SAVED COPIES</p>
            <h2>Pack history</h2>
          </div>
          <span class="pack-count">{{ packs.length }} {{ packs.length === 1 ? 'pack' : 'packs' }}</span>
        </div>

        <div v-if="!packs.length" class="card empty-state">
          <div class="empty-icon" aria-hidden="true">+</div>
          <h3>No Recovery Packs yet</h3>
          <p>Create a ZIP above. It will appear here when it’s ready.</p>
        </div>

        <article v-for="pack in packs" :key="pack.id" class="card pack-row">
          <div class="pack-details">
            <div class="pack-title-line">
              <h3>Recovery Pack #{{ pack.id }}</h3>
              <span :class="['status-badge', `status-${pack.status}`]">{{ pack.status }}</span>
            </div>
            <p class="pack-meta">{{ formatDate(pack.created_at) }} <span>·</span> {{ formatSize(pack.size) }}</p>
            <p v-if="pack.photos_omitted" class="pack-note">
              Some equipment photos were omitted from this pack.
            </p>
            <p v-if="pack.error_message" class="pack-error">{{ pack.error_message }}</p>
          </div>
          <div class="pack-actions">
            <button
              v-if="pack.status === 'failed'"
              class="secondary-button"
              :disabled="!!workingAction || saving"
              @click="retryEmail(pack.id)"
            >
              {{ workingAction === `retry-${pack.id}` ? 'Retrying…' : 'Retry email' }}
            </button>
            <button
              class="download-button"
              :disabled="!!workingAction || saving"
              @click="downloadPack(pack)"
            >
              {{ workingAction === `download-${pack.id}` ? 'Preparing…' : 'Download ZIP' }}
            </button>
          </div>
        </article>
      </section>
    </template>
  </main>
</template>

<style scoped>
.recovery-page {
  display: grid;
  gap: 22px;
  max-width: 1080px;
  margin: 0 auto;
}

.page-heading,
.section-heading,
.pack-title-line,
.pack-row,
.create-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 16px;
}

.page-heading {
  align-items: flex-start;
  padding: 8px 2px 2px;
}

.eyebrow {
  margin: 0 0 5px;
  color: var(--caramel-hover);
  font-size: 11px;
  font-weight: 800;
  letter-spacing: 0.1em;
}

.page-heading h1 {
  margin: 0;
  font-size: clamp(30px, 4vw, 40px);
}

.page-description,
.create-copy > p:last-child {
  margin: 7px 0 0;
  color: var(--muted);
  font-size: 14px;
}

.overview-grid {
  display: grid;
  grid-template-columns: minmax(0, 0.9fr) minmax(360px, 1.1fr);
  gap: 18px;
  align-items: stretch;
}

.estimate-card {
  position: relative;
  display: flex;
  min-height: 225px;
  flex-direction: column;
  justify-content: center;
  overflow: hidden;
  padding: 26px;
  border-radius: var(--radius);
  background: linear-gradient(135deg, var(--espresso), var(--roast));
  color: #fff;
  box-shadow: var(--shadow);
}

.estimate-card .eyebrow {
  color: #e8bc91;
}

.estimate-card h2 {
  margin: 7px 0 2px;
  color: #fff;
  font-size: clamp(32px, 4vw, 44px);
}

.estimate-copy > p:last-child {
  margin: 0;
  color: #e7d8cb;
  font-size: 13px;
}

.estimate-mark {
  position: absolute;
  top: -34px;
  right: 12px;
  color: rgba(255, 255, 255, 0.07);
  font: 220px/1 'Fraunces', Georgia, serif;
  pointer-events: none;
}

.unvalued-note {
  position: relative;
  margin: 18px 0 0;
  color: #e7d8cb;
  font-size: 12px;
}

.settings-card {
  padding: 22px;
}

.section-heading {
  align-items: flex-start;
}

.section-heading h2,
.create-copy h2,
.history-heading h2 {
  margin: 0;
  font-size: 22px;
}

.password-state,
.pack-count {
  flex: 0 0 auto;
  padding: 5px 9px;
  border-radius: 999px;
  font-size: 11px;
  font-weight: 700;
}

.is-ready {
  background: var(--matcha-bg);
  color: var(--matcha);
}

.is-needed {
  background: var(--amber-bg);
  color: var(--amber);
}

.pack-count {
  background: var(--crema);
  color: var(--muted);
}

.settings-form {
  display: grid;
  gap: 12px;
  margin-top: 18px;
}

.settings-form label {
  display: grid;
  gap: 6px;
  color: var(--ink);
  font-size: 12px;
  font-weight: 700;
}

.settings-form input {
  width: 100%;
}

.settings-form small {
  color: var(--muted);
  font-size: 11px;
  font-weight: 400;
}

.save-button,
.primary-button,
.download-button {
  border-color: var(--espresso);
  background: var(--espresso);
  color: #fff;
}

.save-button:hover,
.primary-button:hover,
.download-button:hover {
  border-color: var(--roast);
  background: var(--roast);
}

button:disabled {
  cursor: wait;
  opacity: 0.6;
}

.create-card {
  padding: 21px 24px;
}

.create-copy > p:last-child {
  margin-top: 5px;
}

.create-actions,
.pack-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 9px;
}

.primary-button,
.secondary-button,
.download-button,
.save-button,
.refresh-button {
  min-height: 40px;
}

.secondary-button {
  border-color: var(--border);
  background: var(--crema);
}

.secondary-button:hover,
.refresh-button:hover {
  background: var(--latte);
}

.history-section {
  display: grid;
  gap: 11px;
}

.history-heading {
  align-items: center;
  padding: 1px 2px;
}

.empty-state {
  display: grid;
  justify-items: center;
  padding: 34px 18px;
  text-align: center;
}

.empty-icon {
  display: grid;
  width: 42px;
  height: 42px;
  place-items: center;
  border-radius: 50%;
  background: var(--crema);
  color: var(--caramel);
  font-size: 26px;
}

.empty-state h3 {
  margin: 12px 0 3px;
  font-size: 17px;
}

.empty-state p,
.pack-meta {
  margin: 0;
  color: var(--muted);
  font-size: 12px;
}

.pack-row {
  padding: 16px 18px;
}

.pack-details {
  min-width: 0;
}

.pack-title-line {
  justify-content: flex-start;
  flex-wrap: wrap;
  gap: 9px;
}

.pack-title-line h3 {
  margin: 0;
  font-family: inherit;
  font-size: 15px;
}

.status-badge {
  padding: 4px 8px;
  border-radius: 999px;
  background: var(--crema);
  color: var(--muted);
  font-size: 10px;
  font-weight: 800;
  text-transform: uppercase;
}

.status-emailed {
  background: var(--matcha-bg);
  color: var(--matcha);
}

.status-failed {
  background: var(--berry-bg);
  color: var(--berry);
}

.pack-meta {
  margin-top: 5px;
}

.pack-meta span {
  padding: 0 3px;
}

.pack-note,
.pack-error {
  margin: 5px 0 0;
  font-size: 12px;
}

.pack-note {
  color: var(--muted);
}

.pack-error {
  color: var(--berry);
}

.notice {
  display: grid;
  gap: 3px;
  padding: 12px 15px;
  border: 1px solid transparent;
  border-radius: 10px;
  font-size: 13px;
}

.notice-error {
  border-color: #f5c6c2;
  background: var(--berry-bg);
  color: var(--berry);
}

.notice-success {
  border-color: #b7dfc8;
  background: var(--matcha-bg);
  color: var(--matcha);
}

.loading-card {
  color: var(--muted);
}

.refresh-button {
  flex: 0 0 auto;
  background: var(--milk);
}

@media (max-width: 760px) {
  .overview-grid {
    grid-template-columns: 1fr;
  }

  .estimate-card {
    min-height: 190px;
  }
}

@media (max-width: 560px) {
  .recovery-page {
    gap: 15px;
  }

  .page-heading,
  .create-card,
  .pack-row {
    align-items: stretch;
    flex-direction: column;
  }

  .refresh-button,
  .create-actions > button,
  .pack-actions > button {
    width: 100%;
  }

  .create-actions,
  .pack-actions {
    justify-content: stretch;
  }
}
</style>
