// Maximo de fotos por bloco do documento (vivencia ou texto do aluno).
const WIZARD_BLOCK_PHOTO_LIMIT = 10;

function normalizeWizardEntry(entry = {}) {
  return {
    activityIds: Array.isArray(entry.activityIds) ? entry.activityIds : [],
    photoNote: entry.photoNote || '',
    photos: Array.isArray(entry.photos) ? entry.photos : [],
    // Marca local: bloco que veio de "Informacoes sobre o aluno" (etapa 1).
    ...(entry.fromMainText ? {fromMainText: true} : {}),
    // Bloco "Titulo": fica em negrito e comeca uma nova pagina.
    ...(entry.isTitle ? {isTitle: true} : {})
  };
}

function currentWizardEntry() {
  return normalizeWizardEntry({
    activityIds: wizard.activityIds || [],
    photoNote: wizard.photoNote || '',
    photos: wizard.photos || [],
    // Mantem a marca de bloco vindo de "Informacoes sobre o aluno" ao editar.
    fromMainText: !!wizard.activeFromMainText,
    isTitle: !!wizard.activeIsTitle
  });
}

function hasWizardEntryContent(entry) {
  return !!(entry.activityIds?.length || entry.photoNote || entry.photos?.length);
}

function setActiveWizardEntry(entry = {}) {
  const normalized = normalizeWizardEntry(entry);
  wizard.activityIds = [...normalized.activityIds];
  wizard.photoNote = normalized.photoNote;
  wizard.photos = [...normalized.photos];
  wizard.activeFromMainText = !!normalized.fromMainText;
  wizard.activeIsTitle = !!normalized.isTitle;
}

function clearActiveWizardEntry() {
  wizard.activityIds = [];
  wizard.photoNote = '';
  wizard.photos = [];
  delete wizard.editingEntryIndex;
  delete wizard.activeFromMainText;
  delete wizard.activeIsTitle;
}

function addedActivityIdsOutsideCurrentEntry() {
  return new Set((wizard.entries || [])
    .map(normalizeWizardEntry)
    .filter((_, index) => index !== wizard.editingEntryIndex)
    .flatMap(entry => (entry.activityIds || []).map(String)));
}

function setRegisteredActivitySelectionLock(activeInput, locked) {
  document.querySelectorAll('.wizard-activity').forEach(input => {
    const isActive = input === activeInput;
    const alreadyAdded = input.dataset.alreadyAdded === '1';
    input.disabled = alreadyAdded || (locked && !isActive);
    input.closest('.linked-activity')?.classList.toggle('is-disabled', input.disabled && !isActive);
  });
}

// Divide os blocos de vivencia por paragrafo: cada linha (cada Enter) do texto
// vira um bloco proprio, com "Editar texto/imagens" e "Remover bloco".
// - Todos os pedacos ficam vinculados as mesmas atividades, para que em
//   qualquer um deles seja possivel escolher fotos da atividade.
// - As fotos do bloco original ficam no ultimo pedaco. Como o PDF e o Word ja
//   mostram o texto do bloco linha a linha e as fotos depois, o documento final
//   fica identico ao de antes da divisao.
function splitEntriesByParagraph(entries) {
  return entries.flatMap(entry => {
    const paragraphs = entryNoteParagraphs(entry.photoNote);
    // Um bloco "Titulo" nao e dividido: todo o conteudo dele e o titulo da pagina.
    if (paragraphs.length <= 1 || entry.isTitle) return [entry];
    return paragraphs.map((paragraph, index) => ({
      activityIds: [...(entry.activityIds || [])],
      photoNote: paragraph,
      photos: index === paragraphs.length - 1 ? [...(entry.photos || [])] : [],
      ...(entry.fromMainText ? {fromMainText: true} : {})
    }));
  });
}

// Paragrafos do texto de um bloco de vivencia: cada linha nao vazia e um
// paragrafo (o PDF e o Word tambem quebram o texto do bloco por linha).
function entryNoteParagraphs(value) {
  return String(value || '').split(/\r\n|\r|\n/u).map(part => part.trim()).filter(Boolean);
}

// "Informacoes sobre o aluno" (etapa 1) funciona como o texto das vivencias:
// cada linha (cada Enter) vira um bloco do documento, com "Editar texto/imagens"
// e "Remover bloco", e pode receber fotos. O texto digitado na etapa 1 e movido
// para blocos no inicio do documento (antes das vivencias ja existentes) e o
// campo fica livre para acrescentar mais texto depois. No PDF/Word o resultado
// e o mesmo lugar do documento: logo depois do cabecalho.
function moveMainTextToEntries() {
  const paragraphs = entryNoteParagraphs(wizard.text);
  if (!paragraphs.length) {
    wizard.text = '';
    return 0;
  }
  // Blocos de texto principal ja convertidos ficam no inicio; os novos entram
  // logo depois deles (antes das vivencias de atividades).
  const entries = (wizard.entries || []).map(normalizeWizardEntry);
  let insertAt = 0;
  while (insertAt < entries.length && entries[insertAt].fromMainText) insertAt += 1;
  const added = paragraphs.map(paragraph => ({activityIds: [], photoNote: paragraph, photos: [], fromMainText: true}));
  entries.splice(insertAt, 0, ...added);
  wizard.entries = entries;
  wizard.text = '';
  // Indices de bloco em edicao/destaque se deslocam com os blocos inseridos.
  if (Number.isInteger(wizard.editingEntryIndex) && wizard.editingEntryIndex >= insertAt) wizard.editingEntryIndex += added.length;
  if (Number.isInteger(wizard.focusEntryIndex) && wizard.focusEntryIndex >= insertAt) wizard.focusEntryIndex += added.length;
  persistWizard();
  return added.length;
}
window.moveMainTextToEntries = moveMainTextToEntries;

function wizardEntries() {
  const entries = (wizard.entries || []).map(normalizeWizardEntry);
  const current = currentWizardEntry();
  if (Number.isInteger(wizard.editingEntryIndex)) {
    entries[wizard.editingEntryIndex] = current;
  } else if (hasWizardEntryContent(current)) {
    entries.push(current);
  }
  return splitEntriesByParagraph(entries.filter(hasWizardEntryContent));
}

function bufferStepTwo() {
  const note = $('#wizardPhotoNote');
  const activities = document.querySelectorAll('.wizard-activity');
  if (activities.length) wizard.activityIds = [...document.querySelectorAll('.wizard-activity:checked')].map(input => +input.value);
  if (note) wizard.photoNote = note.value;
  if (Number.isInteger(wizard.editingEntryIndex)) {
    wizard.entries = wizard.entries || [];
    wizard.entries[wizard.editingEntryIndex] = currentWizardEntry();
  }
  persistWizard();
}

function wizardPreviewImages() {
  return (wizard.photos || []).map((src, index) => `
    <div class="wizard-photo-item">
      <img src="${src}" alt="Prévia da imagem ${index + 1}">
      <button class="wizard-photo-remove" type="button" onclick="removeWizardPhoto(${index})" aria-label="Remover imagem">×</button>
      <button class="wizard-photo-edit" type="button" onclick="editWizardPhoto(${index})">Editar</button>
    </div>
  `).join('');
}

function wizardPhotoLoadingHtml(message = 'Carregando imagens no sistema...') {
  return `
    <div class="wizard-photo-loading" role="status" aria-live="polite">
      <span class="wizard-photo-spinner" aria-hidden="true"></span>
      <strong>${esc(message)}</strong>
      <small>Aguarde enquanto a imagem e preparada para edicao.</small>
    </div>
  `;
}

function setWizardPhotoProcessing(processing, message) {
  wizard.isProcessingPhotos = !!processing;
  const previews = $('#wizardPreviews');
  const input = $('#wizardPhotos');
  const dropzone = $('#wizardDropzone');
  if (previews) {
    previews.setAttribute('aria-busy', processing ? 'true' : 'false');
    previews.innerHTML = processing ? wizardPhotoLoadingHtml(message) : wizardPreviewImages();
  }
  if (input) input.disabled = !!processing;
  if (dropzone) {
    dropzone.classList.toggle('is-loading', !!processing);
    dropzone.setAttribute('aria-disabled', processing ? 'true' : 'false');
  }
  document.querySelectorAll('#modal .form-actions button').forEach(button => {
    button.disabled = !!processing;
  });
}

function removeWizardPhoto(index) {
  if (wizard.isProcessingPhotos) return;
  wizard.photos = (wizard.photos || []).filter((_, itemIndex) => itemIndex !== index);
  bufferStepTwo();
  const previews = $('#wizardPreviews');
  if (previews) previews.innerHTML = wizardPreviewImages();
}

async function editWizardPhoto(index) {
  if (wizard.isProcessingPhotos) return;
  const photo = (wizard.photos || [])[index];
  if (!photo || !window.PortalImageEditors?.processDataUrls) return;
  try {
    setWizardPhotoProcessing(true, 'Abrindo imagem para edicao...');
    const result = await window.PortalImageEditors.processDataUrls([photo], 1, {reviewEach: true});
    if (result.photos?.[0]) {
      wizard.photos[index] = result.photos[0];
      wizard.imageEditorMode = result.mode;
      bufferStepTwo();
    }
  } catch (error) {
    alert(error.message || 'Nao foi possivel reeditar a imagem.');
  } finally {
    setWizardPhotoProcessing(false);
  }
}

async function wizardPhotoCheck(input) {
  if (!input?.files?.length) return;
  try {
    const currentPhotos = Array.isArray(wizard.photos) ? wizard.photos : [];
    const remainingSlots = Math.max(0, WIZARD_BLOCK_PHOTO_LIMIT - currentPhotos.length);
    if (!remainingSlots) {
      input.value = '';
      alert(`Este bloco ja possui ${WIZARD_BLOCK_PHOTO_LIMIT} imagens. Remova uma foto antes de adicionar outra.`);
      return;
    }
    if (input.files.length > remainingSlots) {
      input.value = '';
      alert(`O limite e ${WIZARD_BLOCK_PHOTO_LIMIT} imagens por bloco. Voce ainda pode adicionar ${remainingSlots}.`);
      return;
    }
    setWizardPhotoProcessing(true, 'Carregando imagens no sistema...');
    const result = await window.PortalImageEditors.processFiles(input.files, remainingSlots);
    wizard.photos = [...currentPhotos, ...(result.photos || [])].slice(0, WIZARD_BLOCK_PHOTO_LIMIT);
    wizard.imageEditorMode = result.mode;
    input.value = '';
    setWizardPhotoProcessing(false);
    bufferStepTwo();
  } catch (error) {
    alert(error.message || 'Não foi possível ler uma das imagens.');
    input.value = '';
    setWizardPhotoProcessing(false);
  }
}

function wizardActivitiesV2() {
  if ($('#wizardText')) bufferStepOne();
  moveMainTextToEntries();
  // O texto principal (etapa 1) e opcional: so e preciso escolher o aluno.
  if (!wizard.studentId) {
    alert('Selecione um aluno para continuar.');
    return wizardStart();
  }
  const editing = Number.isInteger(wizard.editingEntryIndex);
  const selectedActivityIds = (wizard.activityIds || []).map(String);
  const hasActiveSelection = selectedActivityIds.length > 0;
  // Editando um bloco, atividades ja usadas em outros blocos continuam
  // clicaveis (para pegar fotos delas para este bloco); em bloco novo/vazio
  // ficam bloqueadas para nao importar a mesma atividade duas vezes.
  const addedIds = editing ? new Set() : addedActivityIdsOutsideCurrentEntry();
  // Bloco aberto que ja tem texto ou fotos (editando, ou parecer reaberto com um
  // bloco so): a atividade vinculada mostra o botao para escolher outras fotos.
  const activeBlockHasContent = !!(String(wizard.photoNote || '').trim() || (wizard.photos || []).length);
  const activities = data.activities.map(activity => `
    <label class="linked-activity ${addedIds.has(String(activity.id)) || (hasActiveSelection && !selectedActivityIds.includes(String(activity.id))) ? 'is-disabled' : ''}">
      <input class="wizard-activity" type="checkbox" value="${activity.id}" ${selectedActivityIds.includes(String(activity.id)) ? 'checked' : ''} ${addedIds.has(String(activity.id)) || (hasActiveSelection && !selectedActivityIds.includes(String(activity.id))) ? 'disabled' : ''} data-already-added="${addedIds.has(String(activity.id)) ? '1' : '0'}" onchange="selectRegisteredActivityForDocument(this)">
      <span><strong>${esc(activity.title)}</strong><small>${esc(activity.date)} · ${esc(activity.area)}</small>${(editing || activeBlockHasContent) && selectedActivityIds.includes(String(activity.id)) ? `<button class="ai-adjust linked-activity-photos" type="button" onclick="event.preventDefault();event.stopPropagation();rechooseActivityPhotos('${activity.id}')">Escolher outras fotos desta atividade</button>` : ''}</span>
      ${activity.photos?.[0] ? `<img src="${activity.photos[0]}" alt="Foto">` : ''}
    </label>
  `).join('') || '<p class="muted">Nenhuma atividade cadastrada.</p>';
  wizardOpen(`
    <p class="wizard-step">ETAPA 2 DE 3 · ATIVIDADES E FOTOS</p>
    <h2 class="modal-title">${editing ? 'Editar vivência' : 'Vivências realizadas'}</h2>
    <p class="modal-subtitle">${editing ? 'Altere o texto, as atividades vinculadas ou substitua as imagens deste trecho.' : 'Selecione atividades já cadastradas ou adicione uma nova vivência.'}</p>
    <div class="field">
      <label>Atividades cadastradas</label>
      <div class="linked-activities">${activities}</div>
      <button class="ai-adjust" type="button" onclick="useRegisteredActivities()">+ Usar atividades selecionadas no documento</button>
    </div>
    <div class="field">
      <label>Fotos da atividade <span class="muted">(até ${WIZARD_BLOCK_PHOTO_LIMIT} imagens por bloco)</span></label>
      <label id="wizardDropzone" class="dropzone" ondragover="wizardDrag(event)" ondragleave="wizardLeave()" ondrop="wizardDrop(event)">
        <strong>${wizard.photos?.length ? 'Adicionar mais imagens' : 'Arraste as imagens aqui'}</strong>
        <span>${wizard.photos?.length ? 'As imagens ja editadas continuam abaixo; voce pode reeditar, remover ou acrescentar novas.' : 'ou clique para escolher arquivos'}</span>
        <input id="wizardPhotos" type="file" accept="image/*" multiple onchange="wizardPhotoCheck(this)">
      </label>
      <div id="wizardPreviews" class="image-previews editable-previews">${wizardPreviewImages()}</div>
    </div>
    <div class="field">
      <label>Informações sobre a brincadeira ou as fotos</label>
      <textarea id="wizardPhotoNote" rows="4" oninput="bufferStepTwo()" placeholder="Descreva o que aconteceu, o que o aluno explorou ou demonstrou nas imagens...">${esc(wizard.photoNote || '')}</textarea>
      <button class="ai-adjust" type="button" onclick="adjustTextWithAI();bufferStepTwo()">✦ Revisar texto com IA</button>
      <small class="muted">Organiza a escrita e a pontuação, sem mudar as informações registradas.</small><small class="muted">Dica: escreva [NOME] onde quiser que apareça o nome do aluno ao finalizar o documento.</small>
    </div>
    <div class="form-actions">
      <button class="secondary" type="button" onclick="${editing ? 'finishEntryEdit()' : 'wizardStart()'}">${editing ? 'Salvar e voltar' : 'Voltar'}</button>
      <button class="secondary" type="button" onclick="saveDraftEverywhere()">Salvar rascunho</button>
      <button class="primary" type="button" onclick="wizardReviewV2()">Próximo</button>
    </div>
  `);
  // Editando um bloco: mostra na lista a atividade vinculada a ele.
  if (editing) {
    const linked = document.querySelector('#modal .wizard-activity:checked')?.closest('.linked-activity');
    if (linked) requestAnimationFrame(() => linked.scrollIntoView({block: 'nearest'}));
  }
}

function finishEntryEdit() {
  if (wizard.isProcessingPhotos) return alert('Aguarde o carregamento das imagens terminar.');
  bufferStepTwo();
  // Ao voltar para a revisao, rola ate o bloco que estava sendo editado.
  wizard.focusEntryIndex = wizard.editingEntryIndex;
  // Keep the active fields linked to their block when returning to review.
  return wizardReviewV2({skipBuffer: true});
}

function mainParagraphs() {
  return (wizard.text || '').split(/\n{2,}/).map(part => part.trim()).filter(Boolean);
}

function setMainParagraph(index, value) {
  const paragraphs = mainParagraphs();
  paragraphs[index] = value.trim();
  wizard.text = paragraphs.filter(Boolean).join('\n\n');
  persistWizard();
}

function editMainParagraph(index) {
  const paragraph = mainParagraphs()[index] || '';
  wizardOpen(`
    <p class="wizard-step">EDIÇÃO DO TEXTO PRINCIPAL</p>
    <h2 class="modal-title">Editar parágrafo</h2>
    <p class="modal-subtitle">Altere somente este trecho do documento.</p>
    <div class="field">
      <label>Parágrafo ${index + 1}</label>
      <textarea id="editParagraphText" rows="8">${esc(paragraph)}</textarea>
      <button class="ai-adjust" type="button" onclick="adjustInlineParagraph()">✦ Ajustar texto com IA</button>
    </div>
    <div class="form-actions">
      <button class="secondary" type="button" onclick="wizardReviewV2()">Cancelar</button>
      <button class="primary" type="button" onclick="saveMainParagraph(${index})">Salvar parágrafo</button>
    </div>
  `);
}

function adjustInlineParagraph() {
  const field = $('#editParagraphText');
  if (!field || !field.value.trim()) return;
  const clean = field.value.replace(/\s+/g, ' ').replace(/\s*([,.;:!?])\s*/g, '$1 ').trim();
  field.value = (clean.charAt(0).toUpperCase() + clean.slice(1)).replace(/\s+$/, '') + (/[.!?]$/.test(clean) ? '' : '.');
}

function saveMainParagraph(index) {
  const field = $('#editParagraphText');
  if (!field) return;
  setMainParagraph(index, field.value);
  wizardReviewV2();
}

function editAllMainText() {
  wizardOpen(`
    <p class="wizard-step">ETAPA 1 DE 3 · TEXTO PRINCIPAL</p>
    <h2 class="modal-title">Adicionar informações sobre o aluno</h2>
    <p class="modal-subtitle">O texto escrito aqui é acrescentado ao início do documento. Cada Enter vira um bloco, que pode ser editado, receber fotos ou ser removido na revisão.</p>
    <div class="field">
      <label>Informações sobre o aluno</label>
      <textarea id="wizardText" oninput="bufferStepOne()" placeholder="Descreva as informações do aluno...">${esc(wizard.text || '')}</textarea>
      <button class="ai-adjust" type="button" onclick="adjustTextWithAI();bufferStepOne()">✦ Ajustar texto com IA</button>
      <small class="muted">Dica: escreva [NOME] onde quiser que apareça o nome do aluno ao finalizar o documento.</small>
    </div>
    <div class="form-actions">
      <button class="secondary" type="button" onclick="wizardReviewV2()">Voltar para revisão</button>
      <button class="secondary" type="button" onclick="saveDraftEverywhere()">Salvar rascunho</button>
      <button class="primary" type="button" onclick="bufferStepOne();wizardReviewV2()">Salvar e revisar</button>
    </div>
  `);
}

function editEntry(index) {
  bufferStepTwo();
  const entries = wizardEntries();
  const entry = entries[index];
  if (!entry) return wizardReviewV2();
  wizard.entries = entries;
  wizard.editingEntryIndex = index;
  setActiveWizardEntry(entry);
  persistWizard();
  wizardActivitiesV2();
}

function removeEntry(index) {
  if (!confirm('Remover este bloco do documento?')) return;
  const entries = wizardEntries();
  entries.splice(index, 1);
  wizard.entries = entries;
  clearActiveWizardEntry();
  persistWizard();
  wizardReviewV2();
}

// Marca o bloco como "Titulo": negrito e inicio de nova pagina no documento.
function toggleEntryTitle(index, input) {
  const entries = wizardEntries();
  if (!entries[index]) return;
  if (input.checked) entries[index].isTitle = true;
  else delete entries[index].isTitle;
  wizard.entries = entries;
  clearActiveWizardEntry();
  wizard.focusEntryIndex = index;
  persistWizard();
  if (typeof scheduleWizardAutosave === 'function') scheduleWizardAutosave();
  wizardReviewV2();
}
window.toggleEntryTitle = toggleEntryTitle;

function openDraftWithSavedImages() {
  // Texto principal de pareceres antigos vira blocos, como o das vivencias.
  moveMainTextToEntries();
  // Blocos salvos com varios paragrafos sao divididos (um bloco por paragrafo).
  const entries = splitEntriesByParagraph((wizard.entries || []).map(normalizeWizardEntry).filter(hasWizardEntryContent));
  wizard.entries = entries;
  if (entries.length === 1) {
    wizard.entries = [];
    delete wizard.editingEntryIndex;
    setActiveWizardEntry(entries[0]);
    persistWizard();
    wizardActivitiesV2();
    return;
  }
  persistWizard();
  if (entries.length > 1) {
    wizardReviewV2();
    return;
  }
  wizardStart(false, wizard);
}

function documentDraftHtml() {
  const readOnly = !!wizard.readOnly;
  const paragraphs = mainParagraphs().map((part, index) => `
    <div class="editable-paragraph">
      <p>${esc(part)}</p>
      ${readOnly ? '' : `<button type="button" onclick="editMainParagraph(${index})">Editar parágrafo</button>`}
    </div>
  `).join('');
  // Cada bloco tem um paragrafo (ver splitEntriesByParagraph) e os proprios
  // botoes; data-entry-index permite voltar a revisao exatamente nesse bloco.
  const entries = wizardEntries().map((entry, index) => {
    const note = entry.photoNote ? entryNoteParagraphs(entry.photoNote).map(part => `<p>${esc(part)}</p>`).join('') : '';
    const photos = entry.photos?.length ? `<div class="activity-photos">${entry.photos.map(src => `<img src="${src}" alt="Foto da vivência" onload="fitDocumentPhoto(this)">`).join('')}</div>` : '';
    // A marca de nova pagina so aparece se houver algo antes do bloco.
    const startsPage = entry.isTitle && (index > 0 || mainParagraphs().length > 0 || identificationVisible());
    return `
      ${startsPage ? '<div class="page-break-marker">Nova página</div>' : ''}
      <section class="document-entry editable-entry${entry.isTitle ? ' is-title' : ''}" data-entry-index="${index}">
        ${note}${photos}
        ${readOnly ? '' : `<div class="entry-actions">
          <button type="button" onclick="editEntry(${index})">Editar texto/imagens</button>
          <button type="button" onclick="removeEntry(${index})">Remover bloco</button>
          <label class="entry-title-option"><input type="checkbox" ${entry.isTitle ? 'checked' : ''} onchange="toggleEntryTitle(${index}, this)"> Título</label>
        </div>`}
      </section>
    `;
  }).join('');
  const content = `${paragraphs || (entries ? '' : '<p class="muted">Nenhum texto informado.</p>')}${entries}${finalTextHtml()}`;
  // Portfolio: todo o documento e exibido em letras maiusculas.
  return wizard.documentType === 'portfolio' ? `<div class="doc-uppercase">${content}</div>` : content;
}


function configuredFinalText() {
  try {
    return String((JSON.parse(localStorage.getItem(HEADER_KEY) || '{}') || {}).finalText || '').trim();
  } catch (_) {
    return '';
  }
}

function finalTextHtml() {
  const text = String(wizard.finalText || configuredFinalText()).trim();
  if (!wizard.useFinalText || !text) return '';
  return `<section class="document-entry final-text-entry">${finalTextToHtml(text)}</section>`;
}

function finalTextOptionHtml() {
  return `<label class="final-text-option"><input type="checkbox" ${effectiveShowHeader(wizard.showHeader, wizard.documentType) ? 'checked' : ''} onchange="toggleWizardHeader(this)"> Exibir cabeçalho e dados do aluno</label><label class="final-text-option"><input type="checkbox" ${wizard.useFinalText ? 'checked' : ''} onchange="toggleFinalText(this)"> Adicionar texto no final</label>${wizard.useFinalText ? '<button class="secondary" type="button" onclick="editFinalText()">Editar texto final</button>' : ''}`;
}

function toggleFinalText(input) {
  wizard.useFinalText = !!input?.checked;
  wizard.finalTextTouched = true;
  if (wizard.useFinalText && !finalTextHasContent(wizard.finalText)) wizard.finalText = configuredFinalText();
  persistWizard();
  if (wizard.useFinalText && !finalTextHasContent(wizard.finalText)) return editFinalText();
  wizardReviewV2();
}

async function ensureReportDetail(id) {
  const current = data.reports.find(item => String(item.id) === String(id) || String(item.databaseId) === String(id));
  const databaseId = current?.databaseId || current?.id || id;
  if (current?.hasFullData && (current.entries || []).some(entry => (entry.photos || []).length)) return current;
  const response = await fetch(`api.php?resource=reports&id=${encodeURIComponent(databaseId)}`);
  if (!response.ok) throw new Error('Nao foi possivel carregar as imagens do documento.');
  const detail = (await response.json())[0];
  if (!detail) return current || null;
  detail.status = ['done', 'concluido', 'concluído', 'entregue'].includes(String(detail.status).toLowerCase()) ? 'done' : 'draft';
  const index = data.reports.findIndex(item => String(item.id) === String(detail.id) || String(item.databaseId) === String(detail.id) || String(item.id) === String(id));
  if (index >= 0) data.reports[index] = {...data.reports[index], ...detail, hasFullData: true};
  else data.reports.unshift({...detail, hasFullData: true});
  const studentIndex = data.students.findIndex(student => String(student.id) === String(detail.studentId));
  if (studentIndex >= 0) data.students[studentIndex] = {...data.students[studentIndex], name: detail.name, birthDate: detail.birthDate, classId: detail.classId};
  else data.students.push({id: detail.studentId, name: detail.name, birthDate: detail.birthDate, classId: detail.classId, avatar: detail.name.split(/\s+/).slice(0, 2).map(word => word[0]).join('').toUpperCase()});
  return data.reports[index >= 0 ? index : 0];
}

function wizardAddMore() {
  bufferStepTwo();
  const current = currentWizardEntry();
  if (hasWizardEntryContent(current) && !Number.isInteger(wizard.editingEntryIndex)) {
    wizard.entries = [...(wizard.entries || []), current];
  }
  clearActiveWizardEntry();
  persistWizard();
  wizardActivitiesV2();
}

async function refreshSelectedRegisteredActivities(selectedIds = []) {
  const selected = new Set(selectedIds.map(String));
  if (!selected.size) return;
  const selectedActivities = (data.activities || []).filter(activity => selected.has(String(activity.id)));
  const needsRefresh = selectedActivities.length !== selected.size
    || selectedActivities.some(activity => !Array.isArray(activity.photos));
  if (!needsRefresh) return;
  try {
    const response = await fetch('api.php?resource=activities');
    if (!response.ok) return;
    const activities = await response.json();
    if (Array.isArray(activities)) data.activities = activities;
  } catch (error) {
    console.warn('Nao foi possivel recarregar as fotos das atividades.', error);
  }
}

async function importSelectedRegisteredActivities() {
  const selected = (wizard.activityIds || []).map(String);
  wizard.lastImportCancelled = false;
  await refreshSelectedRegisteredActivities(selected);
  const current = currentWizardEntry();
  const currentIsOnlySelection = current.activityIds.length && !current.photoNote && !current.photos.length;
  const entries = (wizard.entries || []).map(normalizeWizardEntry).filter(hasWizardEntryContent);
  const existingBase = currentIsOnlySelection ? entries : [...entries, current].filter(hasWizardEntryContent);
  const existing = new Set(existingBase.flatMap(entry => (entry.activityIds || []).map(String)));
  const selectedActivities = data.activities
    .filter(activity => selected.includes(String(activity.id)) && !existing.has(String(activity.id)));
  const additions = [];
  for (const activity of selectedActivities) {
    const entry = await registeredActivityEntry(activity);
    if (entry) additions.push(entry);
    else wizard.lastImportCancelled = true;
  }
  if (additions.length) {
    wizard.entries = currentIsOnlySelection ? [...entries, ...additions] : [...entries, current, ...additions].filter(hasWizardEntryContent);
    clearActiveWizardEntry();
  }
  return additions.length;
}

async function registeredActivityEntry(activity) {
  const photos = Array.isArray(activity.photos) ? [...activity.photos] : [];
  const selectedPhotos = await chooseRegisteredActivityPhotos(activity, photos);
  if (selectedPhotos === null) return null;
  let editedPhotos = selectedPhotos;
  if (selectedPhotos.length && window.PortalImageEditors?.processDataUrls) {
    const result = await window.PortalImageEditors.processDataUrls(selectedPhotos, selectedPhotos.length, {reviewEach: true});
    editedPhotos = result.photos;
    wizard.imageEditorMode = result.mode;
  }
  return {activityIds: [activity.id], photoNote: activity.note || activity.title, photos: editedPhotos};
}

// maxCount: quantas fotos ainda cabem no bloco (limite de WIZARD_BLOCK_PHOTO_LIMIT).
function chooseRegisteredActivityPhotos(activity, photos = [], maxCount = WIZARD_BLOCK_PHOTO_LIMIT) {
  if (!photos.length) return Promise.resolve([]);
  return new Promise(resolve => {
    const shell = document.createElement('dialog');
    shell.className = 'activity-photo-picker-shell';
    shell.innerHTML = `
      <div class="activity-photo-picker">
        <button class="image-editor-close" type="button" data-photo-cancel aria-label="Fechar">x</button>
        <p class="wizard-step">SELECIONE AS FOTOS</p>
        <h2>${esc(activity.title || 'Atividade')}</h2>
        <p class="modal-subtitle">Escolha ate ${maxCount} imagem(ns) para este bloco. Depois disso, cada imagem escolhida abrira no editor.</p>
        <div class="activity-photo-mosaic">
          ${photos.map((photo, index) => `
            <label class="activity-photo-choice">
              <input type="checkbox" value="${index}">
              <img src="${photo}" alt="Foto ${index + 1}">
              <span>Usar foto ${index + 1}</span>
            </label>
          `).join('')}
        </div>
        <div class="form-actions">
          <button class="secondary" type="button" data-photo-none>Adicionar sem imagens</button>
          <button class="secondary" type="button" data-photo-cancel>Cancelar</button>
          <button class="primary" type="button" data-photo-use>Usar selecionadas</button>
        </div>
      </div>`;
    document.body.append(shell);
    if (typeof shell.showModal === 'function') shell.showModal();
    else shell.setAttribute('open', '');
    const close = value => {
      if (typeof shell.close === 'function' && shell.open) shell.close();
      shell.remove();
      resolve(value);
    };
    shell.addEventListener('cancel', event => {
      event.preventDefault();
      close(null);
    });
    shell.querySelectorAll('[data-photo-cancel]').forEach(button => button.addEventListener('click', () => close(null)));
    shell.querySelector('[data-photo-none]')?.addEventListener('click', () => close([]));
    shell.querySelector('[data-photo-use]')?.addEventListener('click', () => {
      const indexes = [...shell.querySelectorAll('input[type="checkbox"]:checked')].map(input => Number(input.value));
      if (!indexes.length) {
        alert('Selecione pelo menos uma imagem ou escolha Adicionar sem imagens.');
        return;
      }
      if (indexes.length > maxCount) {
        alert(`Escolha no maximo ${maxCount} imagem(ns) para este bloco (limite de ${WIZARD_BLOCK_PHOTO_LIMIT} por bloco).`);
        return;
      }
      close(indexes.map(index => photos[index]).filter(Boolean));
    });
  });
}

// Abre de novo as fotos de uma atividade para escolher outras imagens para o
// bloco que esta sendo editado. As fotos escolhidas sao ACRESCENTADAS as que o
// bloco ja tem (as antigas podem ser removidas pelo x) e o texto e mantido.
// A atividade fica vinculada ao bloco.
async function rechooseActivityPhotos(activityId) {
  if (wizard.isProcessingPhotos) return alert('Aguarde o carregamento das imagens terminar.');
  bufferStepTwo();
  await refreshSelectedRegisteredActivities([activityId]);
  const activity = (data.activities || []).find(item => String(item.id) === String(activityId));
  if (!activity) return alert('Nao foi possivel localizar esta atividade.');
  const remainingSlots = WIZARD_BLOCK_PHOTO_LIMIT - (wizard.photos || []).length;
  if (remainingSlots <= 0) return alert(`Este bloco ja possui ${WIZARD_BLOCK_PHOTO_LIMIT} imagens. Remova uma foto antes de adicionar outra.`);
  const chosen = await chooseRegisteredActivityPhotos(activity, Array.isArray(activity.photos) ? activity.photos : [], remainingSlots);
  if (!chosen || !chosen.length) return;
  try {
    setWizardPhotoProcessing(true, 'Abrindo imagens para edicao...');
    let edited = chosen;
    if (window.PortalImageEditors?.processDataUrls) {
      const result = await window.PortalImageEditors.processDataUrls(chosen, chosen.length, {reviewEach: true});
      edited = result.photos;
      wizard.imageEditorMode = result.mode;
    }
    wizard.photos = [...(wizard.photos || []), ...edited];
    const ids = (wizard.activityIds || []).map(String);
    if (!ids.includes(String(activity.id))) wizard.activityIds = [...(wizard.activityIds || []), activity.id];
    if (Number.isInteger(wizard.editingEntryIndex)) {
      wizard.entries = wizard.entries || [];
      wizard.entries[wizard.editingEntryIndex] = currentWizardEntry();
    }
    persistWizard();
  } catch (error) {
    alert(error.message || 'Nao foi possivel carregar as fotos da atividade.');
  } finally {
    setWizardPhotoProcessing(false);
  }
  wizardActivitiesV2();
}
window.rechooseActivityPhotos = rechooseActivityPhotos;

async function selectRegisteredActivityForDocument(input) {
  // Bloco aberto com conteudo (editando um bloco, ou parecer reaberto com um
  // bloco so, que abre direto em "Vivencias realizadas"): marcar uma atividade,
  // inclusive a que ja estava vinculada e foi desmarcada, abre as fotos dela
  // para escolher imagens para ESTE bloco, em vez de tentar criar um bloco novo
  // (o que era ignorado quando a atividade ja estava no proprio bloco).
  const noteField = $('#wizardPhotoNote');
  const blockHasContent = !!(String(noteField ? noteField.value : (wizard.photoNote || '')).trim() || (wizard.photos || []).length);
  if (input?.checked && (Number.isInteger(wizard.editingEntryIndex) || blockHasContent)) {
    input.checked = false;
    return rechooseActivityPhotos(input.value);
  }
  if (!input?.checked) {
    bufferStepTwo();
    setRegisteredActivitySelectionLock(input, false);
    return;
  }
  setRegisteredActivitySelectionLock(input, true);
  const label = input.closest('.linked-activity');
  label?.classList.add('is-importing');
  try {
    bufferStepTwo();
    const count = await importSelectedRegisteredActivities();
    if (!count) {
      input.checked = false;
      bufferStepTwo();
      return;
    }
    persistWizard();
    wizardActivitiesV2();
  } catch (error) {
    console.error(error);
    alert(error.message || 'Nao foi possivel anexar a atividade ao documento.');
    input.checked = false;
    bufferStepTwo();
  } finally {
    setRegisteredActivitySelectionLock(input, false);
    label?.classList.remove('is-importing');
  }
}

async function useRegisteredActivities() {
  if (wizard.isProcessingPhotos) return alert('Aguarde o carregamento das imagens terminar.');
  bufferStepTwo();
  const count = await importSelectedRegisteredActivities();
  if (!count) {
    if (!wizard.lastImportCancelled) alert('Selecione uma atividade ainda não adicionada.');
    return;
  }
  persistWizard();
  alert(`${count} atividade(s) adicionada(s) ao documento.`);
  wizardActivitiesV2();
}

async function wizardReviewV2(options = {}) {
  if (wizard.isProcessingPhotos) return alert('Aguarde a edicao das imagens terminar antes de avancar.');
  if (!options.skipBuffer) bufferStepTwo();
  if ($('#wizardText')) bufferStepOne();
  moveMainTextToEntries();
  const current = currentWizardEntry();
  if (current.activityIds.length && !current.photoNote && !current.photos.length) await importSelectedRegisteredActivities();
  persistWizard();
  const student = data.students.find(item => String(item.id) === String(wizard.studentId));
  if (!student) return alert('Não foi possível localizar o aluno deste documento.');
  wizardOpen(`
    <p class="wizard-step">ETAPA 3 DE 3 · REVISÃO</p>
    <h2 class="modal-title">Rascunho do documento</h2>
    <p class="modal-subtitle">Clique em um parágrafo ou bloco para editar exatamente o trecho desejado.</p>
    <div class="review-toolbar">
      <button class="secondary" type="button" onclick="editAllMainText()">+ Adicionar texto sobre o aluno</button>
      <button class="primary review-add-entry" type="button" onclick="wizardAddMore()">+ Adicionar nova vivência</button>
      ${finalTextOptionHtml()}
    </div>
    <div class="review-box">${configuredHeaderHtml()}${studentDocumentHeader(student)}${documentTypePreview()}${documentDraftHtml()}</div>
    <div class="form-actions">
      <button class="secondary" type="button" onclick="wizardActivitiesV2()">Voltar</button>
      <button class="secondary" type="button" onclick="saveWizardDraft()">Salvar rascunho</button>
      <button class="primary" type="button" onclick="wizardFinalizeV3()">Finalizar documento</button>
    </div>
  `);
  // Voltando de "Salvar e voltar": rola ate o bloco editado e destaca por instantes.
  if (Number.isInteger(wizard.focusEntryIndex)) {
    const target = document.querySelector(`#modal .document-entry[data-entry-index="${wizard.focusEntryIndex}"]`);
    delete wizard.focusEntryIndex;
    if (target) {
      requestAnimationFrame(() => target.scrollIntoView({block: 'center'}));
      target.classList.add('entry-focus');
      setTimeout(() => target.classList.remove('entry-focus'), 2500);
    }
  }
}

function applyNameTag(text, studentName) {
  const value = String(text || '');
  const name = String(studentName || '').trim();
  if (!value || !name) return value;
  return value.replace(/\[nome\]/gi, name);
}

function applyNameTagToWizard(studentName) {
  if (!studentName) return;
  wizard.text = applyNameTag(wizard.text, studentName);
  wizard.photoNote = applyNameTag(wizard.photoNote, studentName);
  wizard.finalText = applyNameTag(wizard.finalText, studentName);
  (wizard.entries || []).forEach(entry => { entry.photoNote = applyNameTag(entry.photoNote, studentName); });
}

async function wizardFinalizeV3() {
  try {
    if (wizard.isProcessingPhotos) return alert('Aguarde a edicao das imagens terminar antes de finalizar.');
    bufferStepTwo();
    const student = data.students.find(item => String(item.id) === String(wizard.studentId));
    applyNameTagToWizard(student?.name);
    const report = wizardReport();
    const result = await PortalPhotoSync.saveReport({
        ...wizardPersistenceContext(),
        student: {name: student.name, birthDate: student.birthDate || '', classId: student.classId || 1},
        text: report.text,
        documentType: report.documentType,
        activityIds: report.activityIds,
        entries: report.entries,
        useFinalText: !!report.useFinalText,
        showHeader: wizard.showHeader,
        finalText: report.finalText || '',
        imageEditorMode: wizard.imageEditorMode || 'none'
    });
    report.databaseId = result.id;
    wizard.databaseId = result.id;
    report.hasFullData = true;
    report.status = 'review';
    save();
    wizardOpen(`
      <p class="wizard-step">PRÉVIA FINAL</p>
      <h2 class="modal-title">Documento pronto para entrega</h2>
      <p class="modal-subtitle">Rascunho salvo no banco de dados. Se precisar alterar algo, volte para edição.</p>
      <div class="review-box">${configuredHeaderHtml()}${studentDocumentHeader(student)}${documentTypePreview()}${documentDraftHtml()}</div>
      <div class="form-actions">
        <button class="secondary" type="button" onclick="wizardReviewV2()">Voltar para edição</button>
        <button class="primary" type="button" onclick="deliverReport(${report.id})">Entregar documento</button>
      </div>
    `);
  } catch (error) {
    console.error(error);
    alert(error.message);
  }
}

async function editReport(id) {
  wizardAvailabilityReports = null;
  let report = data.reports.find(item => String(item.id) === String(id) || String(item.databaseId) === String(id));
  if (!report) return;
  if (report.status === 'done') {
    const openDeliveredReport = item => {
      const student = data.students.find(studentItem => String(studentItem.id) === String(item.studentId)) || {
        id: item.studentId,
        name: item.name || 'Aluno',
        birthDate: item.birthDate || '',
        classId: item.classId || 1
      };
      wizard = {
        databaseId: item.databaseId || item.id,
        periodId: item.periodId,
        studentId: item.studentId,
        text: item.text || '',
        documentType: normalizeDocumentType(item.documentType),
        activityIds: [],
        photoNote: '',
        photos: [],
        entries: item.entries || [{activityIds: item.activityIds || [], photoNote: item.photoNote || '', photos: item.photos || []}],
        useFinalText: !!item.useFinalText,
        showHeader: item.showHeader,
        finalText: item.finalText || '',
        readOnly: true
      };
      wizardOpen(`
        <p class="wizard-step">DOCUMENTO ENTREGUE</p>
        <h2 class="modal-title">RevisÃ£o do documento</h2>
        <p class="modal-subtitle">VisualizaÃ§Ã£o completa do documento entregue. Para editar, reabra o documento como rascunho.</p>
        <div class="review-box">${configuredHeaderHtml()}${studentDocumentHeader(student)}${documentTypePreview()}${item.hasFullData ? documentDraftHtml() : '<p class="muted">Carregando conteÃºdo completo do documento...</p>'}</div>
        <div class="form-actions">
          <button class="secondary" type="button" onclick="wizardClose()">Fechar</button>
          <button class="secondary" type="button" onclick="reopenReport(${item.id})">Reabrir documento</button>
          <button class="secondary" type="button" onclick="openDirectorEmailModal(${item.id})">Enviar e-mail</button>
          <button class="secondary" type="button" onclick="downloadPdf(${item.id})">Baixar PDF</button>
          <button class="primary" type="button" onclick="downloadReport(${item.id})">Baixar DOCX</button>
        </div>
      `);
    };
    openDeliveredReport(report);
    if (!report.hasFullData) {
      ensureReportDetail(id)
        .then(fullReport => {
          if (fullReport && document.querySelector('#modal')?.open) openDeliveredReport(fullReport);
        })
        .catch(error => {
          console.warn(error);
          const box = document.querySelector('#modal .review-box');
          if (box) box.insertAdjacentHTML('beforeend', '<p class="muted">NÃ£o foi possÃ­vel carregar as imagens agora. Tente novamente em instantes.</p>');
        });
    }
    return;
  }
  if (!report.hasFullData) {
    wizardOpen(`
      <p class="wizard-step">CARREGANDO DOCUMENTO</p>
      <h2 class="modal-title">Abrindo o documento completo</h2>
      <p class="modal-subtitle">Buscando textos e imagens salvas...</p>
    `);
    try {
      report = await ensureReportDetail(id);
    } catch (error) {
      alert(error.message || 'Nao foi possivel abrir o documento completo.');
      wizardClose();
      return;
    }
  }
  if (!report) return;
  wizard = {
    databaseId: report.databaseId,
    localReportId: report.id,
    periodId: report.periodId,
    studentId: report.studentId,
    text: report.text || '',
    documentType: normalizeDocumentType(report.documentType),
    activityIds: [],
    photoNote: '',
    photos: [],
    entries: report.entries || [{activityIds: report.activityIds || [], photoNote: report.photoNote || '', photos: report.photos || []}],
    useFinalText: !!report.useFinalText,
    showHeader: report.showHeader,
    finalText: report.finalText || '',
    readOnly: report.status === 'done'
  };
  const student = data.students.find(item => String(item.id) === String(report.studentId));
  if (report.status === 'done') {
    wizardOpen(`
      <p class="wizard-step">DOCUMENTO ENTREGUE</p>
      <h2 class="modal-title">Revisão do documento</h2>
      <p class="modal-subtitle">Visualização completa do documento entregue. Para editar, reabra o documento como rascunho.</p>
      <div class="review-box">${configuredHeaderHtml()}${studentDocumentHeader(student)}${documentTypePreview()}${documentDraftHtml()}</div>
      <div class="form-actions">
        <button class="secondary" type="button" onclick="wizardClose()">Fechar</button>
        <button class="secondary" type="button" onclick="reopenReport(${report.id})">Reabrir documento</button>
        <button class="secondary" type="button" onclick="openDirectorEmailModal(${report.id})">Enviar e-mail</button>
        <button class="secondary" type="button" onclick="downloadPdf(${report.id})">Baixar PDF</button>
        <button class="primary" type="button" onclick="downloadReport(${report.id})">Baixar DOCX</button>
      </div>
    `);
    return;
  }
  delete wizard.readOnly;
  openDraftWithSavedImages();
}

async function reopenReport(id) {
  try {
    const report = await ensureReportDetail(id);
    if (!report) throw new Error('Documento nao encontrado.');
    const databaseId = report.databaseId || report.id;
    const response = await fetch('api.php?resource=reports', {
      method: 'POST',
      headers: {'Content-Type': 'application/json'},
      body: JSON.stringify({reopenId: databaseId})
    });
    const result = await response.json();
    if (!response.ok || !result.ok) throw new Error(result.error || 'Nao foi possivel reabrir o documento.');
    report.status = 'draft';
    report.deliveredAt = null;
    report.hasFullData = true;
    wizardClose();
    editReport(report.id);
  } catch (error) {
    alert(error.message || 'Nao foi possivel reabrir o documento.');
  }
}

const downloadReportBeforeDetailLoad = window.downloadReport?.bind(window);
const downloadPdfBeforeDetailLoad = window.downloadPdf?.bind(window);

if (downloadReportBeforeDetailLoad) {
  window.downloadReport = async function downloadReportWithDetail(id) {
    return downloadReportBeforeDetailLoad(id);
  };
}

if (downloadPdfBeforeDetailLoad) {
  window.downloadPdf = async function downloadPdfWithDetail(id) {
    return downloadPdfBeforeDetailLoad(id);
  };
}

window.ensureReportDetail = ensureReportDetail;
window.reopenReport = reopenReport;

let reportAutosaveTimer = null;
let reportAutosaveRunning = false;
let reportAutosaveQueued = false;

function persistReportDataSnapshot() {
  try {
    const snapshot = typeof compactForStorage === 'function' ? compactForStorage(data) : data;
    localStorage.setItem(KEY, JSON.stringify(snapshot));
  } catch (error) {
    console.warn('Nao foi possivel salvar a copia local do rascunho.', error);
  }
}

function ensureLocalWizardDraft() {
  try {
    if (!wizard || wizard.readOnly) return null;
    const studentId = wizard.studentId;
    if (!studentId || (!String(wizard.text || '').trim() && !wizardEntries().length)) return null;
    const entries = wizardEntries();
    const activityIds = [...new Set(entries.flatMap(entry => entry.activityIds || []))];
    let report = currentWizardReport();
    if (!report) {
      report = {id: Date.now(), studentId, status: 'draft'};
      data.reports.unshift(report);
    }
    Object.assign(report, {
      periodId: wizard.periodId || activeWizardPeriodId(),
      text: wizard.text || '',
      documentType: normalizeDocumentType(wizard.documentType),
      activityIds,
      entries,
      useFinalText: !!wizard.useFinalText,
      showHeader: wizard.showHeader,
      finalText: wizard.useFinalText ? (wizard.finalText || '') : '',
      photoNote: entries.map(entry => entry.photoNote).filter(Boolean).join('\n\n'),
      status: 'draft'
    });
    wizard.localReportId = report.id;
    persistReportDataSnapshot();
    return report;
  } catch (error) {
    console.warn('Nao foi possivel preparar o rascunho local.', error);
    return null;
  }
}

async function autosaveWizardDraft() {
  if (reportAutosaveRunning) {
    reportAutosaveQueued = true;
    return;
  }
  const student = data.students.find(item => String(item.id) === String(wizard.studentId || ''));
  if (!student || wizard.readOnly || wizard.isProcessingPhotos) return;
  const text = String(wizard.text || '').trim();
  const entries = wizardEntries();
  if (!text && !entries.length) return;
  const sourceWizard = wizard;
  const savedContext = {studentId: student.id, documentType: wizard.documentType, periodId: wizard.periodId || activeWizardPeriodId()};
  const localReport = ensureLocalWizardDraft();
  reportAutosaveRunning = true;
  try {
    const activityIds = [...new Set(entries.flatMap(entry => entry.activityIds || []))];
    const finalText = typeof configuredFinalText === 'function' ? configuredFinalText() : '';
    const result = await PortalPhotoSync.saveReport({
        draft: true,
        ...wizardPersistenceContext(),
        student: {name: student.name, birthDate: student.birthDate || '', classId: student.classId || 1},
        text: wizard.text || '',
        documentType: normalizeDocumentType(wizard.documentType),
        activityIds,
        entries,
        useFinalText: !!wizard.useFinalText,
      showHeader: wizard.showHeader,
        finalText: wizard.useFinalText ? (wizard.finalText || finalText) : '',
        imageEditorMode: wizard.imageEditorMode || 'none'
    });
    if (localReport) localReport.databaseId = result.id;
    persistReportDataSnapshot();
    // A delayed save must not bind another student/type to the previous document.
    if (wizard !== sourceWizard || !matchesWizardReport(savedContext, wizard.studentId, wizard.documentType, wizard.periodId || activeWizardPeriodId())) return;
    wizard.databaseId = result.id;
    persistWizard();
  } catch (error) {
    console.warn(error.message || error);
  } finally {
    reportAutosaveRunning = false;
    if (reportAutosaveQueued) {
      reportAutosaveQueued = false;
      scheduleWizardAutosave();
    }
  }
}

function scheduleWizardAutosave() {
  clearTimeout(reportAutosaveTimer);
  reportAutosaveTimer = setTimeout(autosaveWizardDraft, 1400);
}

window.flushWizardDraftAutosave = function flushWizardDraftAutosave() {
  if ($('#wizardText')) bufferStepOne();
  if ($('#wizardPhotoNote')) bufferStepTwo();
  clearTimeout(reportAutosaveTimer);
  ensureLocalWizardDraft();
  autosaveWizardDraft();
};

window.cancelWizardDraftAutosave = function cancelWizardDraftAutosave() {
  clearTimeout(reportAutosaveTimer);
  reportAutosaveQueued = false;
};

async function saveWizardDraftNow({notify = true, closeAfter = false} = {}) {
  if ($('#wizardText')) bufferStepOne();
  if ($('#wizardPhotoNote')) bufferStepTwo();
  const student = data.students.find(item => String(item.id) === String(wizard.studentId || ''));
  if (!student) throw new Error('Selecione um aluno antes de salvar.');
  const localReport = ensureLocalWizardDraft();
  if (typeof render === 'function') render();
  const entries = wizardEntries();
  const activityIds = [...new Set(entries.flatMap(entry => entry.activityIds || []))];
  const finalText = typeof configuredFinalText === 'function' ? configuredFinalText() : '';
  const result = await PortalPhotoSync.saveReport({
      draft: true,
      ...wizardPersistenceContext(),
      student: {name: student.name, birthDate: student.birthDate || '', classId: student.classId || 1},
      text: wizard.text || '',
      documentType: normalizeDocumentType(wizard.documentType),
      activityIds,
      entries,
      useFinalText: !!wizard.useFinalText,
      showHeader: wizard.showHeader,
      finalText: wizard.useFinalText ? (wizard.finalText || finalText) : '',
      imageEditorMode: wizard.imageEditorMode || 'none'
  });
  wizard.databaseId = result.id;
  if (localReport) {
    localReport.id = result.id;
    localReport.databaseId = result.id;
    localReport.hasFullData = true;
  }
  persistWizard();
  persistReportDataSnapshot();
  if (typeof loadReports === 'function') loadReports().catch(error => console.warn(error));
  if (closeAfter) wizardClose();
  if (notify) alert('Rascunho salvo com sucesso.');
  return result;
}

window.saveInitialDraft = async function saveInitialDraftReliable() {
  try {
    await saveWizardDraftNow();
  } catch (error) {
    alert(error.message || 'Nao foi possivel salvar o rascunho.');
  }
};

window.saveDraftEverywhere = async function saveDraftEverywhereReliable() {
  try {
    await saveWizardDraftNow();
  } catch (error) {
    alert(error.message || 'Nao foi possivel salvar o rascunho.');
  }
};

window.saveWizardDraft = async function saveWizardDraftReliable() {
  return window.saveDraftEverywhere();
};

const originalBufferStepOneForAutosave = window.bufferStepOne;
if (typeof originalBufferStepOneForAutosave === 'function') {
  window.bufferStepOne = function bufferStepOneWithAutosave(...args) {
    const result = originalBufferStepOneForAutosave.apply(this, args);
    try {
      ensureLocalWizardDraft();
    } catch (error) {
      console.warn('Autosave local ignorado para manter o fluxo do parecer.', error);
    }
    scheduleWizardAutosave();
    return result;
  };
}

const originalBufferStepTwoForAutosave = window.bufferStepTwo;
window.bufferStepTwo = function bufferStepTwoWithAutosave(...args) {
  const result = originalBufferStepTwoForAutosave?.apply(this, args);
  try {
    ensureLocalWizardDraft();
  } catch (error) {
    console.warn('Autosave local ignorado para manter o fluxo do parecer.', error);
  }
  scheduleWizardAutosave();
  return result;
};

document.addEventListener('blur', event => {
  if (event.target?.id === 'wizardText') window.flushWizardDraftAutosave?.();
}, true);

document.querySelector('#modal')?.addEventListener('close', () => {
  if (!wizard || wizard.readOnly || (!String(wizard.text || '').trim() && !wizardEntries().length)) return;
  ensureLocalWizardDraft();
  persistWizard();
  if (typeof render === 'function') render();
  autosaveWizardDraft();
});

window.addEventListener('pagehide', () => {
  if ($('#wizardText')) bufferStepOne();
  ensureLocalWizardDraft();
  persistWizard();
});

// Marca a orientacao da foto da previa e recorta as faixas cinza (#f6f8f6) gravadas
// pelo editor de imagem antigo; o Word e o PDF fazem o mesmo no servidor.
function fitDocumentPhoto(image) {
  const width = image.naturalWidth, height = image.naturalHeight;
  image.classList.toggle('is-landscape', width > height * 1.05);
  if (!width || !height || image.dataset.trimmed) return;
  image.dataset.trimmed = '1';
  const canvas = document.createElement('canvas');
  canvas.width = width; canvas.height = height;
  const context = canvas.getContext('2d', {willReadFrequently: true});
  context.drawImage(image, 0, 0);
  let pixels;
  try { pixels = context.getImageData(0, 0, width, height).data; } catch (error) { return; }
  const isPadding = (column, position) => {
    const length = column ? height : width;
    for (let i = 0; i < 48; i += 1) {
      const other = Math.floor(i * (length - 1) / 47);
      const at = 4 * (column ? other * width + position : position * width + other);
      if (Math.abs(pixels[at] - 246) > 7 || Math.abs(pixels[at + 1] - 248) > 7 || Math.abs(pixels[at + 2] - 246) > 7) return false;
    }
    return true;
  };
  for (const column of [true, false]) {
    const size = column ? width : height;
    let before = 0, after = 0;
    while (before < size / 2 && isPadding(column, before)) before += 1;
    while (after < size / 2 && isPadding(column, size - 1 - after)) after += 1;
    if (before < 8 || after < 8 || Math.abs(before - after) > 4 || size - before - after < 20) continue;
    const output = document.createElement('canvas');
    output.width = column ? width - before - after - 2 : width;
    output.height = column ? height : height - before - after - 2;
    output.getContext('2d').drawImage(canvas, column ? before + 1 : 0, column ? 0 : before + 1, output.width, output.height, 0, 0, output.width, output.height);
    image.src = output.toDataURL('image/jpeg', .9);
    delete image.dataset.trimmed;
    return;
  }
}
