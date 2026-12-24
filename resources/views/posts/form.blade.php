@extends('layouts.app')

@section('title', $post->exists ? 'Редактировать пост' : 'Создать пост')

@section('content')
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
    <div>
        <h1 class="h3 fw-bold mb-1">{{ $post->exists ? 'Редактирование поста' : 'Новый кросс-пост' }}</h1>
        <p class="text-muted small mb-0">Единый редактор с проверкой лимитов под каждую выбранную площадку</p>
    </div>
    <a href="{{ route('posts.index') }}" class="btn btn-outline-secondary btn-sm">
        <i class="bi bi-arrow-left me-1"></i>К списку постов
    </a>
</div>

@if ($isPublishedEdit ?? false)
    <div class="alert alert-info">
        <i class="bi bi-info-circle me-1"></i>
        Пост уже опубликован на части или всех площадках. Вы можете изменить <strong>заголовок</strong> и <strong>текст / подпись</strong> — изменения отправятся в очередь обновления на опубликованных площадках. Загрузка/удаление медиа и состав каналов заблокированы, чтобы не нарушать существующие публикации.
    </div>
@elseif ($channels->isEmpty())
    <div class="alert alert-warning">
        <i class="bi bi-exclamation-circle me-1"></i>
        У вас нет активных каналов. Сначала <a href="{{ route('channels.create') }}" class="alert-link">добавьте канал</a>.
    </div>
@endif

<form method="POST"
      action="{{ $post->exists ? route('posts.update', $post) : route('posts.store') }}"
      enctype="multipart/form-data">
    @csrf
    @if ($post->exists)
        @method('PUT')
    @endif

    <div class="row g-4">
        <div class="col-lg-7">
            <div class="card border-primary-subtle mb-4">
                <div class="card-header bg-primary-subtle py-2 px-3 d-flex justify-content-between align-items-center">
                    <span class="fw-semibold small text-primary-emphasis">
                        <i class="bi bi-stars me-1"></i>AI-ассистент (GigaChat)
                    </span>
                    <button type="button" class="btn btn-sm btn-link text-decoration-none p-0" data-bs-toggle="collapse" data-bs-target="#aiAssistantBody" aria-expanded="true">
                        Свернуть / развернуть
                    </button>
                </div>
                <div class="collapse show" id="aiAssistantBody">
                    <div class="card-body p-3">
                        <div class="row g-2 mb-2">
                            <div class="col-sm-8">
                                <input type="text" id="aiPromptInput" class="form-control form-control-sm" placeholder="О чём написать пост? Например: анонс нового релиза бота">
                            </div>
                            <div class="col-sm-4">
                                <select id="aiToneSelect" class="form-select form-select-sm">
                                    <option value="friendly">Дружелюбный</option>
                                    <option value="informative">Информативный</option>
                                    <option value="official">Деловой</option>
                                </select>
                            </div>
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center">
                            <button type="button" class="btn btn-sm btn-primary ai-action-btn" data-action="generate">
                                <i class="bi bi-magic me-1"></i>Сгенерировать пост
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-primary ai-action-btn" data-action="improve">
                                <i class="bi bi-pencil-square me-1"></i>Улучшить текст
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-secondary ai-action-btn" data-action="compress">
                                <i class="bi bi-arrows-collapse me-1"></i>Сжать под медиа (≤1024)
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-success ai-action-btn" data-action="hashtags">
                                <i class="bi bi-hash me-1"></i>Подобрать хештеги
                            </button>
                            <button type="button" class="btn btn-sm btn-outline-dark d-none" id="aiUndoBtn">
                                <i class="bi bi-arrow-counterclockwise me-1"></i>Отменить правку AI
                            </button>
                            <span id="aiSpinner" class="spinner-border spinner-border-sm text-primary d-none" role="status" aria-hidden="true"></span>
                        </div>
                        <div id="aiFeedback" class="small mt-2 d-none"></div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-body p-4">
                    <div class="mb-3">
                        <label for="title" class="form-label">Заголовок (опционально, для RSS и WordPress)</label>
                        <input type="text" name="title" id="title" value="{{ old('title', $post->title) }}" class="form-control" placeholder="Например: Итоги недели в команде">
                    </div>

                    <div class="mb-3">
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-1">
                            <label for="bodyInput" class="form-label mb-0">Текст публикации</label>
                            <span class="badge text-bg-light border" id="totalCharBadge">0 символов</span>
                        </div>
                        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-2">
                            <div class="btn-group btn-group-sm" role="group" aria-label="Форматирование текста">
                                <button type="button" class="btn btn-outline-secondary fmt-btn" data-wrap="**" data-placeholder="жирный" title="Жирный (**текст**)">
                                    <strong>B</strong>
                                </button>
                                <button type="button" class="btn btn-outline-secondary fmt-btn" data-wrap="*" data-placeholder="курсив" title="Курсив (*текст*)">
                                    <em>I</em>
                                </button>
                                <button type="button" class="btn btn-outline-secondary fmt-btn" data-wrap="~~" data-placeholder="зачёркнутый" title="Зачёркнутый (~~текст~~)">
                                    <s>S</s>
                                </button>
                                <button type="button" class="btn btn-outline-secondary fmt-btn" data-wrap="`" data-placeholder="код" title="Код (`текст`)">
                                    <code>&lt;/&gt;</code>
                                </button>
                            </div>
                            <button type="button" class="btn btn-outline-primary btn-sm" id="togglePreviewBtn">
                                <i class="bi bi-eye me-1"></i>Предпросмотр
                            </button>
                        </div>
                        <textarea name="body" id="bodyInput" rows="8" class="form-control" placeholder="Введите текст поста..." required>{{ old('body', $post->body) }}</textarea>
                        <div id="markdownPreviewBox" class="border rounded bg-light p-3 mt-2 d-none">
                            <div class="small text-muted fw-semibold mb-1"><i class="bi bi-eye me-1"></i>Предпросмотр форматирования:</div>
                            <div id="markdownPreviewContent" class="small"></div>
                        </div>
                        <div class="form-text">Поддерживается разметка: <code>**жирный**</code>, <code>*курсив*</code>, <code>~~зачёркнутый~~</code>, <code>`код`</code>. Для VK разметка автоматически очищается.</div>
                    </div>

                    <div class="mb-3">
                        <label for="mediaInput" class="form-label">Изображения и GIF (до 10 МБ)</label>
                        <input type="file" name="media[]" id="mediaInput" class="form-control" accept="image/jpeg,image/png,image/webp,image/gif,.gif" multiple @disabled($isPublishedEdit ?? false)>
                        <div class="form-text">Поддерживаются JPG, PNG, WebP и анимированные GIF (до 10 МБ). При добавлении фото или GIF у Telegram лимит подписи снижается с 4096 до 1024 символов.</div>
                    </div>

                    @if ($post->exists && $post->media->isNotEmpty())
                        <div class="mb-3">
                            <div class="small fw-semibold mb-2">Загруженные медиафайлы в S3:</div>
                            <div class="d-flex flex-wrap gap-2" id="existingMediaContainer">
                                @foreach ($post->media as $item)
                                    @php
                                        $isGif = strtolower((string) $item->mime_type) === 'image/gif'
                                            || strtolower(pathinfo((string) $item->original_name, PATHINFO_EXTENSION)) === 'gif';
                                    @endphp
                                    <div class="border rounded p-2 bg-light text-center existing-media-card position-relative" style="width: 120px;">
                                        @if ($isGif)
                                            <span class="badge text-bg-dark position-absolute top-0 end-0 m-1" style="font-size: 0.65rem;">GIF</span>
                                        @endif
                                        <img src="{{ $mediaUrls[$item->id] }}" alt="{{ $item->original_name }}" class="rounded thumb-preview mb-1">
                                        <div class="small text-truncate mb-1" title="{{ $item->original_name }}">{{ $item->original_name }}</div>
                                        @if (! ($isPublishedEdit ?? false))
                                            <div class="form-check form-check-inline m-0">
                                                <input class="form-check-input remove-media-checkbox" type="checkbox" name="remove_media[]" value="{{ $item->id }}" id="removeMedia{{ $item->id }}">
                                                <label class="form-check-label small text-danger" for="removeMedia{{ $item->id }}">Удалить</label>
                                            </div>
                                        @else
                                            <span class="badge text-bg-secondary" style="font-size: 0.65rem;">Закреплено</span>
                                        @endif
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif

                    <div id="newMediaPreview" class="d-flex flex-wrap gap-2"></div>
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="card mb-4">
                <div class="card-header bg-white py-3">
                    <h2 class="h6 fw-bold mb-0"><i class="bi bi-diagram-3 me-2 text-primary"></i>Целевые каналы</h2>
                </div>
                <div class="card-body">
                    @foreach ($channels as $channel)
                        @php
                            $meta = $platformsConfig[$channel->platform] ?? ['label' => $channel->platform, 'icon' => 'bi-broadcast', 'badge_class' => 'bg-secondary'];
                            $checked = in_array($channel->id, $selectedChannelIds);
                        @endphp
                        <div class="form-check border rounded p-2 px-3 mb-2 bg-light-subtle">
                            <input class="form-check-input channel-checkbox ms-0 me-2"
                                   type="checkbox"
                                   name="channels[]"
                                   value="{{ $channel->id }}"
                                   id="channel_{{ $channel->id }}"
                                   data-platform="{{ $channel->platform }}"
                                   data-name="{{ $channel->name }}"
                                   @checked($checked)
                                   @disabled($isPublishedEdit ?? false)>
                            <label class="form-check-label d-flex align-items-center justify-content-between" for="channel_{{ $channel->id }}">
                                <span class="fw-semibold">{{ $channel->name }}</span>
                                <span class="badge {{ $meta['badge_class'] }}">
                                    <i class="bi {{ $meta['icon'] }} me-1"></i>{{ $meta['label'] }}
                                </span>
                            </label>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                    <h2 class="h6 fw-bold mb-0"><i class="bi bi-speedometer2 me-2 text-primary"></i>Живые лимиты площадок</h2>
                    <span class="small text-muted" id="mediaCountLabel">Медиа: 0</span>
                </div>
                <div class="card-body" id="limitsContainer">
                    <p class="text-muted small mb-0">Выберите хотя бы один канал, чтобы увидеть лимиты.</p>
                </div>
            </div>

            @if (! ($isPublishedEdit ?? false))
                <div class="card mb-4">
                    <div class="card-header bg-white py-3">
                        <h2 class="h6 fw-bold mb-0"><i class="bi bi-clock me-2 text-primary"></i>Режим и время публикации</h2>
                    </div>
                    <div class="card-body">
                        @php
                            $currentMode = old('mode', $post->status === 'scheduled' ? 'scheduled' : 'draft');
                        @endphp
                        <div class="btn-group w-100 mb-3" role="group">
                            <input type="radio" class="btn-check" name="mode" id="modeDraft" value="draft" @checked($currentMode === 'draft')>
                            <label class="btn btn-outline-secondary" for="modeDraft">
                                <i class="bi bi-file-earmark me-1"></i>Черновик
                            </label>
                            <input type="radio" class="btn-check" name="mode" id="modeScheduled" value="scheduled" @checked($currentMode === 'scheduled')>
                            <label class="btn btn-outline-primary" for="modeScheduled">
                                <i class="bi bi-calendar-check me-1"></i>Запланировать
                            </label>
                            <input type="radio" class="btn-check" name="mode" id="modePublishNow" value="publish_now" @checked($currentMode === 'publish_now')>
                            <label class="btn btn-outline-success" for="modePublishNow">
                                <i class="bi bi-send me-1"></i>Опубликовать сейчас
                            </label>
                        </div>

                        <div id="publishNowHint" class="alert alert-success py-2 px-3 small {{ $currentMode === 'publish_now' ? '' : 'd-none' }}">
                            <i class="bi bi-lightning-charge me-1"></i>Пост сразу попадёт в очередь Redis и отправится во все выбранные каналы.
                        </div>

                        <div id="scheduleBlock" class="{{ $currentMode === 'scheduled' ? '' : 'd-none' }}">
                            <label for="scheduled_at" class="form-label">Дата и время публикации</label>
                            <input type="datetime-local" name="scheduled_at" id="scheduled_at" value="{{ $scheduledAtLocal }}" class="form-control">
                            <div class="form-text">
                                <i class="bi bi-globe2 me-1"></i>Время в вашем поясе: <strong>{{ $userTimezone }} ({{ $timezoneOffset }})</strong>. При сохранении переводится в UTC.
                            </div>
                        </div>
                    </div>
                </div>
            @endif

            <button type="submit" class="btn btn-primary btn-lg w-100" @disabled(! ($isPublishedEdit ?? false) && $channels->isEmpty())>
                <i class="bi bi-check2-circle me-1"></i>{{ ($isPublishedEdit ?? false) ? 'Сохранить и обновить на площадках' : ($post->exists ? 'Сохранить изменения' : 'Сохранить пост') }}
            </button>
        </div>
    </div>
</form>
@endsection

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const PLATFORMS = @json($platformsConfig);

    const titleInput = document.getElementById('title');
    const bodyInput = document.getElementById('bodyInput');
    const totalCharBadge = document.getElementById('totalCharBadge');
    const mediaInput = document.getElementById('mediaInput');
    const newMediaPreview = document.getElementById('newMediaPreview');
    const limitsContainer = document.getElementById('limitsContainer');
    const mediaCountLabel = document.getElementById('mediaCountLabel');
    const channelCheckboxes = document.querySelectorAll('.channel-checkbox');
    const removeMediaCheckboxes = document.querySelectorAll('.remove-media-checkbox');
    const modeDraft = document.getElementById('modeDraft');
    const modeScheduled = document.getElementById('modeScheduled');
    const modePublishNow = document.getElementById('modePublishNow');
    const publishNowHint = document.getElementById('publishNowHint');
    const scheduleBlock = document.getElementById('scheduleBlock');
    const scheduledInput = document.getElementById('scheduled_at');

    let selectedFiles = [];

    function syncFileInput() {
        const dt = new DataTransfer();
        selectedFiles.forEach(file => dt.items.add(file));
        mediaInput.files = dt.files;
    }

    function renderNewMediaPreview() {
        newMediaPreview.innerHTML = '';
        selectedFiles.forEach((file, index) => {
            const card = document.createElement('div');
            card.className = 'border rounded p-2 bg-light text-center position-relative';
            card.style.width = '120px';

            const img = document.createElement('img');
            img.className = 'rounded thumb-preview mb-1';
            img.alt = file.name;

            const reader = new FileReader();
            reader.onload = e => { img.src = e.target.result; };
            reader.readAsDataURL(file);

            const name = document.createElement('div');
            name.className = 'small text-truncate mb-1';
            name.title = file.name;
            name.textContent = file.name;

            const btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-sm btn-outline-danger py-0 px-2';
            btn.textContent = 'Убрать';
            btn.addEventListener('click', () => {
                selectedFiles.splice(index, 1);
                syncFileInput();
                renderNewMediaPreview();
                updateLimits();
            });

            card.appendChild(img);
            card.appendChild(name);
            card.appendChild(btn);
            newMediaPreview.appendChild(card);
        });
    }

    function countActiveExistingMedia() {
        const existingCards = document.querySelectorAll('.existing-media-card');
        if (removeMediaCheckboxes.length === 0) {
            return existingCards.length;
        }
        let count = 0;
        removeMediaCheckboxes.forEach(cb => {
            const card = cb.closest('.existing-media-card');
            if (cb.checked) {
                card?.classList.add('opacity-50');
            } else {
                card?.classList.remove('opacity-50');
                count++;
            }
        });
        return count;
    }

    function updateLimits() {
        const titleVal = titleInput ? titleInput.value.trim() : '';
        const textLength = bodyInput.value.length;
        const mediaCount = countActiveExistingMedia() + selectedFiles.length;
        const hasMedia = mediaCount > 0;

        totalCharBadge.textContent = `${textLength} символов`;
        mediaCountLabel.textContent = `Медиа: ${mediaCount}`;

        const checked = Array.from(channelCheckboxes).filter(cb => cb.checked);
        if (checked.length === 0) {
            limitsContainer.innerHTML = '<p class="text-muted small mb-0">Выберите хотя бы один канал, чтобы увидеть лимиты.</p>';
            return;
        }

        limitsContainer.innerHTML = '';

        checked.forEach(cb => {
            const platform = cb.dataset.platform;
            const channelName = cb.dataset.name;
            const rules = PLATFORMS[platform];
            if (!rules) return;

            const titleExtra = (titleVal.length > 0 && (platform === 'telegram' || platform === 'vk'))
                ? (titleVal.length + 2)
                : 0;
            const effectiveLength = textLength + titleExtra;

            const textLimit = hasMedia && rules.max_caption_length
                ? Number(rules.max_caption_length)
                : Number(rules.max_text_length);
            const mediaLimit = Number(rules.max_media);

            const textOver = effectiveLength > textLimit;
            const mediaOver = mediaCount > mediaLimit;
            const textWarn = !textOver && effectiveLength >= textLimit * 0.85;
            const mediaWarn = !mediaOver && mediaCount > 0 && mediaCount === mediaLimit;

            let boxClass = 'border-success-subtle bg-success-subtle text-success-emphasis';
            let statusIcon = 'bi-check-circle-fill text-success';
            if (textOver || mediaOver) {
                boxClass = 'border-danger bg-danger-subtle text-danger-emphasis';
                statusIcon = 'bi-x-circle-fill text-danger';
            } else if (textWarn || mediaWarn) {
                boxClass = 'border-warning bg-warning-subtle text-warning-emphasis';
                statusIcon = 'bi-exclamation-triangle-fill text-warning';
            }

            const hints = [];
            if (titleExtra > 0) {
                hints.push('Учтён заголовок (+2 символа переноса).');
            }
            if (platform === 'telegram' && hasMedia) {
                hints.push('С фото действует лимит подписи 1024 символа вместо 4096.');
            }
            if (textOver) {
                hints.push(`Превышен лимит текста на ${effectiveLength - textLimit} симв. — при адаптации текст будет обрезан.`);
            }
            if (mediaOver) {
                hints.push(`Максимум ${mediaLimit} медиафайлов для ${rules.label}.`);
            }

            const item = document.createElement('div');
            item.className = `border rounded p-2 px-3 mb-2 small ${boxClass}`;
            item.innerHTML = `
                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 fw-semibold">
                    <span><i class="bi ${statusIcon} me-1"></i>${channelName} (${rules.label})</span>
                    <span class="text-nowrap">${effectiveLength} / ${textLimit} симв. · ${mediaCount} / ${mediaLimit} медиа</span>
                </div>
                ${hints.length ? `<div class="mt-1">${hints.join(' ')}</div>` : ''}
            `;
            limitsContainer.appendChild(item);
        });
    }

    function toggleSchedule() {
        if (!modeScheduled || !modePublishNow || !scheduleBlock || !scheduledInput) return;
        const isScheduled = modeScheduled.checked;
        scheduleBlock.classList.toggle('d-none', !isScheduled);
        publishNowHint?.classList.toggle('d-none', !modePublishNow.checked);
        scheduledInput.required = isScheduled;
    }

    titleInput?.addEventListener('input', updateLimits);
    bodyInput.addEventListener('input', updateLimits);
    channelCheckboxes.forEach(cb => cb.addEventListener('change', updateLimits));
    removeMediaCheckboxes.forEach(cb => cb.addEventListener('change', updateLimits));

    mediaInput?.addEventListener('change', () => {
        selectedFiles = Array.from(mediaInput.files);
        renderNewMediaPreview();
        updateLimits();
    });

    modeDraft?.addEventListener('change', toggleSchedule);
    modeScheduled?.addEventListener('change', toggleSchedule);
    modePublishNow?.addEventListener('change', toggleSchedule);

    toggleSchedule();
    updateLimits();

    // Панель форматирования Markdown и живой предпросмотр
    const previewBtn = document.getElementById('togglePreviewBtn');
    const previewBox = document.getElementById('markdownPreviewBox');
    const previewContent = document.getElementById('markdownPreviewContent');

    function escapeHtml(str) {
        return str
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function renderMarkdownPreview(raw) {
        if (!raw.trim()) {
            return '<span class="text-muted">Введите текст, чтобы увидеть предпросмотр…</span>';
        }
        const escaped = escapeHtml(raw.replace(/\r\n?/g, '\n'));
        const codeBlocks = [];
        let res = escaped.replace(/`([^`\n]+)`/g, (_, inner) => {
            const key = `\u0000CODE_${codeBlocks.length}\u0000`;
            codeBlocks.push({ key, html: `<code>${inner}</code>` });
            return key;
        });
        res = res.replace(/(?<!\*)\*\*(?!\s)([^\n]+?)(?<!\s)\*\*(?!\*)/g, '<strong>$1</strong>');
        res = res.replace(/~~(?!\s)([^\n]+?)(?<!\s)~~/g, '<del>$1</del>');
        res = res.replace(/(?<!\*)\*(?!\s)([^\*\n]+?)(?<!\s)\*(?!\*)/g, '<em>$1</em>');
        codeBlocks.forEach(item => {
            res = res.replace(item.key, item.html);
        });
        return res.replace(/\n/g, '<br>');
    }

    function updatePreviewIfVisible() {
        if (previewBox && previewContent && !previewBox.classList.contains('d-none')) {
            previewContent.innerHTML = renderMarkdownPreview(bodyInput.value);
        }
    }

    document.querySelectorAll('.fmt-btn').forEach(btn => {
        btn.addEventListener('click', () => {
            const wrap = btn.dataset.wrap || '';
            const placeholder = btn.dataset.placeholder || 'текст';
            const start = bodyInput.selectionStart ?? bodyInput.value.length;
            const end = bodyInput.selectionEnd ?? bodyInput.value.length;
            const selected = bodyInput.value.slice(start, end) || placeholder;
            const replacement = `${wrap}${selected}${wrap}`;

            bodyInput.focus();
            bodyInput.setRangeText(replacement, start, end, 'select');
            bodyInput.dispatchEvent(new Event('input', { bubbles: true }));
        });
    });

    previewBtn?.addEventListener('click', () => {
        if (!previewBox) return;
        const hidden = previewBox.classList.toggle('d-none');
        previewBtn.innerHTML = hidden
            ? '<i class="bi bi-eye me-1"></i>Предпросмотр'
            : '<i class="bi bi-eye-slash me-1"></i>Скрыть предпросмотр';
        updatePreviewIfVisible();
    });

    bodyInput.addEventListener('input', updatePreviewIfVisible);

    // AI-ассистент (GigaChat)
    const aiPromptInput = document.getElementById('aiPromptInput');
    const aiToneSelect = document.getElementById('aiToneSelect');
    const aiUndoBtn = document.getElementById('aiUndoBtn');
    const aiSpinner = document.getElementById('aiSpinner');
    const aiFeedback = document.getElementById('aiFeedback');
    const aiButtons = document.querySelectorAll('.ai-action-btn');
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || document.querySelector('input[name="_token"]')?.value
        || '';
    let aiPrevSnapshot = null;

    function showAiFeedback(message, isError = false) {
        if (!aiFeedback) return;
        aiFeedback.className = `small mt-2 alert py-2 px-3 mb-0 ${isError ? 'alert-danger' : 'alert-success'}`;
        aiFeedback.textContent = message;
    }

    function setAiLoading(loading) {
        aiSpinner?.classList.toggle('d-none', !loading);
        aiButtons.forEach(btn => { btn.disabled = loading; });
    }

    aiButtons.forEach(btn => {
        btn.addEventListener('click', async () => {
            const action = btn.dataset.action;
            const mediaCount = countActiveExistingMedia() + selectedFiles.length;

            if (action === 'generate' && !aiPromptInput?.value.trim()) {
                showAiFeedback('Введите тему в поле «О чём написать пост?».', true);
                aiPromptInput?.focus();
                return;
            }
            if (action !== 'generate' && !bodyInput.value.trim()) {
                showAiFeedback('Сначала введите или сгенерируйте текст публикации.', true);
                bodyInput.focus();
                return;
            }

            setAiLoading(true);
            aiFeedback?.classList.add('d-none');

            try {
                const resp = await fetch('{{ route('ai.assist') }}', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                    },
                    body: JSON.stringify({
                        action,
                        prompt: aiPromptInput?.value.trim() || '',
                        text: bodyInput.value,
                        tone: aiToneSelect?.value || 'friendly',
                        has_media: mediaCount > 0,
                    }),
                });
                const data = await resp.json();

                if (!resp.ok || !data.ok) {
                    showAiFeedback(data.message || 'Не удалось получить ответ от GigaChat.', true);
                    return;
                }

                aiPrevSnapshot = {
                    title: titleInput ? titleInput.value : '',
                    body: bodyInput.value,
                };
                aiUndoBtn?.classList.remove('d-none');

                if (action === 'generate') {
                    if (titleInput && typeof data.title === 'string' && data.title.trim() !== '') {
                        titleInput.value = data.title.trim();
                        titleInput.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    bodyInput.value = data.body || '';
                    showAiFeedback('Черновик сгенерирован через GigaChat.');
                } else if (action === 'improve') {
                    bodyInput.value = data.body || bodyInput.value;
                    showAiFeedback('Текст улучшен через GigaChat.');
                } else if (action === 'compress') {
                    bodyInput.value = data.body || bodyInput.value;
                    showAiFeedback('Текст сжат под лимит медиа.');
                } else if (action === 'hashtags' && data.hashtags) {
                    bodyInput.value = `${bodyInput.value.trim()}\n\n${data.hashtags}`;
                    showAiFeedback('Хештеги добавлены в конец поста.');
                }

                bodyInput.dispatchEvent(new Event('input', { bubbles: true }));
            } catch (err) {
                showAiFeedback('Ошибка сети при обращении к AI-ассистенту.', true);
            } finally {
                setAiLoading(false);
            }
        });
    });

    aiUndoBtn?.addEventListener('click', () => {
        if (!aiPrevSnapshot) return;
        if (titleInput) {
            titleInput.value = aiPrevSnapshot.title;
            titleInput.dispatchEvent(new Event('input', { bubbles: true }));
        }
        bodyInput.value = aiPrevSnapshot.body;
        bodyInput.dispatchEvent(new Event('input', { bubbles: true }));
        aiPrevSnapshot = null;
        aiUndoBtn.classList.add('d-none');
        showAiFeedback('Правка AI отменена.');
    });
});
</script>
@endpush
