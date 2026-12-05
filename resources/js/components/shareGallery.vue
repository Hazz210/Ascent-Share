<script setup>
import { ref, computed, nextTick } from 'vue'
import { niceFileSize, timeUntilExpiration, getApiUrl } from '../utils'
import { Boxes, Check, Play, Loader2, FileImage, FileVideo, FileIcon } from 'lucide-vue-next'

// The gallery version of the download page: header bar, stat chips, then a
// grid of thumbnails with inline video and tick-to-download selection. It has
// several root nodes so they sit straight in the download panel. The default
// slot (downloader.vue's processing banners and sender's message) renders
// between the chips and the grid.

const props = defineProps({
  share: { type: Object, required: true },
  shareCode: { type: String, required: true },
  password: { type: String, default: '' }
})

const emit = defineEmits(['download-all'])

const apiUrl = getApiUrl()
const mediaUrl = (url) => (url ? `${apiUrl || ''}${url}` : null)

const files = computed(() => props.share?.files ?? [])
const galleryFiles = computed(() => files.value.filter((f) => f.preview))
const otherFiles = computed(() => files.value.filter((f) => !f.preview))

const topFolder = (file) => (file.full_path || '').split('/')[0]

// Flat, in the share's file order. Headings only when there are two or more
// top-level folders.
const sections = computed(() => {
  const groups = []
  const byFolder = new Map()
  for (const file of galleryFiles.value) {
    const folder = topFolder(file)
    if (!byFolder.has(folder)) {
      const group = { folder, files: [] }
      byFolder.set(folder, group)
      groups.push(group)
    }
    byFolder.get(folder).files.push(file)
  }
  const namedFolders = groups.filter((g) => g.folder).length
  return groups.map((g) => ({ ...g, heading: namedFolders >= 2 ? g.folder : '' }))
})

// ── Selection ───────────────────────────────────────────────────────────────
const selected = ref(new Set())
const selectedCount = computed(() => selected.value.size)
const isSelected = (file) => selected.value.has(file.id)

const toggle = (file) => {
  const next = new Set(selected.value)
  next.has(file.id) ? next.delete(file.id) : next.add(file.id)
  selected.value = next
}
const selectAll = () => {
  selected.value = new Set(files.value.map((f) => f.id))
}
const clearSelection = () => {
  selected.value = new Set()
}

// ── Inline video: only one plays at a time ──────────────────────────────────
const playingId = ref(null)

const isPlayableVideo = (file) =>
  file.preview?.kind === 'video' && file.preview.status === 'ready' && file.preview.video_url

// The <video> that is showing, set by its template ref
let playingVideo = null
const setPlayingVideo = (el) => {
  playingVideo = el
}

const playVideo = async (file) => {
  playingId.value = file.id
  await nextTick()
  // autoplay alone can need a second tap on iOS. Calling play() straight
  // after the swap is still part of the tap, so it starts first time. If the
  // browser refuses, the controls are there to start it by hand.
  const video = playingVideo
  if (video && typeof video.play === 'function') {
    try {
      const started = video.play()
      if (started && typeof started.catch === 'function') started.catch(() => {})
    } catch {
      // Ignored: see above
    }
  }
}

const onTileClick = (file) => {
  if (file.preview.kind === 'video') {
    // Videos play on a body click; their tick is the only way to select them
    if (isPlayableVideo(file) && playingId.value !== file.id) playVideo(file)
    return
  }
  // Photos do nothing on click until something is selected
  if (selectedCount.value > 0) toggle(file)
}

// Video tiles are buttons for the keyboard. Only keys on the tile itself
// count, so Space on the video's own controls or on the tick still works.
const onTileKeydown = (event, file) => {
  if (event.target !== event.currentTarget) return
  if (event.key !== 'Enter' && event.key !== ' ') return
  event.preventDefault()
  onTileClick(file)
}

const tileIsButton = (file) => isPlayableVideo(file) && playingId.value !== file.id

const duration = (seconds) => {
  if (seconds == null) return ''
  const total = Math.round(seconds)
  return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`
}

// ── Downloads ───────────────────────────────────────────────────────────────
const downloadDisabled = computed(() => props.share.status === 'pending' || props.share.status === 'failed')

const onDownload = () => {
  if (selectedCount.value === 0) {
    emit('download-all')
    return
  }
  // Same hidden-form pattern as the protected "download all": the password
  // goes in the body, never the URL.
  const form = document.createElement('form')
  form.action = `${apiUrl}/api/shares/${props.shareCode}/download/selected`
  form.method = 'POST'
  // Keep the share order, not the order things were ticked in
  for (const file of files.value.filter(isSelected)) {
    const input = document.createElement('input')
    input.type = 'hidden'
    input.name = 'files[]'
    input.value = file.id
    form.appendChild(input)
  }
  if (props.share.password_protected && props.password) {
    const passwordInput = document.createElement('input')
    passwordInput.type = 'hidden'
    passwordInput.name = 'password'
    passwordInput.value = props.password
    form.appendChild(passwordInput)
  }
  document.body.appendChild(form)
  form.submit()
  setTimeout(() => document.body.removeChild(form), 0)
}
</script>

<template>
  <div class="gallery-header">
    <h1 class="gallery-title">
      <Boxes />
      <span>{{ share.name }}</span>
    </h1>
    <div class="gallery-actions">
      <div class="gallery-selection" v-if="selectedCount > 0">
        <span>{{ $t('gallery.selected', { n: selectedCount }) }}</span>
        <span aria-hidden="true">·</span>
        <button type="button" class="gallery-link" @click="selectAll">{{ $t('gallery.select_all') }}</button>
        <span aria-hidden="true">·</span>
        <button type="button" class="gallery-link" @click="clearSelection">{{ $t('gallery.clear') }}</button>
      </div>
      <button type="button" class="secondary gallery-download" :disabled="downloadDisabled" @click="onDownload">
        <template v-if="selectedCount > 0">{{ $t('gallery.download_selected', { n: selectedCount }) }}</template>
        <template v-else>{{ $t('gallery.download_all') }}</template>
      </button>
    </div>
  </div>

  <div class="gallery-stats">
    <div class="stat">{{ niceFileSize(share.size) }}</div>
    <div class="stat">{{ $t('share.contains.count', { value: share.file_count }) }}</div>
    <div class="stat" v-if="!share.expires_at">{{ $t('share.never_expires') }}</div>
    <div class="stat" v-else>
      {{
        $t('share.expires.in', {
          days: timeUntilExpiration(share.expires_at).days,
          hours: timeUntilExpiration(share.expires_at).hours,
          minutes: timeUntilExpiration(share.expires_at).minutes
        })
      }}
    </div>
  </div>

  <slot />

  <div class="gallery-body" :class="{ 'gallery-body--selecting': selectedCount > 0 }">
    <section class="gallery-section" v-for="section in sections" :key="section.folder">
      <h2 class="gallery-folder" v-if="section.heading">{{ section.heading }}</h2>
      <div class="gallery-grid">
        <div
          v-for="file in section.files"
          :key="file.id"
          class="gallery-tile"
          :class="{
            'gallery-tile--selected': isSelected(file),
            'gallery-tile--video': file.preview.kind === 'video',
            'gallery-tile--playing': playingId === file.id,
            'gallery-tile--neutral': !(file.preview.status === 'ready' && file.preview.thumb_url)
          }"
          :title="file.name"
          :tabindex="tileIsButton(file) ? 0 : undefined"
          :role="tileIsButton(file) ? 'button' : undefined"
          :aria-label="tileIsButton(file) ? file.name : undefined"
          @click="onTileClick(file)"
          @keydown="onTileKeydown($event, file)"
        >
          <video
            v-if="playingId === file.id && isPlayableVideo(file)"
            :ref="setPlayingVideo"
            :src="mediaUrl(file.preview.video_url)"
            controls
            playsinline
            autoplay
            @click.stop
          ></video>
          <template v-else-if="file.preview.status === 'ready' && file.preview.thumb_url">
            <img :src="mediaUrl(file.preview.thumb_url)" :alt="file.name" loading="lazy" />
            <template v-if="file.preview.kind === 'video'">
              <span class="gallery-play"><Play /></span>
              <span class="gallery-duration" v-if="file.preview.duration_seconds != null">
                {{ duration(file.preview.duration_seconds) }}
              </span>
            </template>
          </template>
          <div class="gallery-placeholder" v-else-if="file.preview.status === 'pending'">
            <Loader2 class="gallery-spinner" />
            <span class="gallery-placeholder-name">{{ $t('gallery.preparing') }}</span>
          </div>
          <div class="gallery-placeholder" v-else>
            <FileVideo v-if="file.preview.kind === 'video'" />
            <FileImage v-else />
            <span class="gallery-placeholder-name">{{ file.name }}</span>
          </div>

          <button
            type="button"
            class="gallery-check"
            role="checkbox"
            :aria-checked="isSelected(file)"
            :aria-label="file.name"
            @click.stop="toggle(file)"
          >
            <Check />
          </button>
        </div>
      </div>
    </section>

    <div class="gallery-other" v-if="otherFiles.length">
      <h2 class="gallery-folder">{{ $t('gallery.other_files') }}</h2>
      <div
        v-for="file in otherFiles"
        :key="file.id"
        class="gallery-other-row"
        :class="{ 'gallery-other-row--selected': isSelected(file) }"
      >
        <button
          type="button"
          class="gallery-check"
          role="checkbox"
          :aria-checked="isSelected(file)"
          :aria-label="file.name"
          @click="toggle(file)"
        >
          <Check />
        </button>
        <span class="gallery-other-name">
          <FileIcon />
          {{ file.full_path ? `${file.full_path}/${file.name}` : file.name }}
        </span>
        <span class="gallery-other-size">{{ niceFileSize(file.size) }}</span>
      </div>
    </div>
  </div>
</template>
