// assets/components/upload_files.js
import requestAxios from "../rootRequest";

/**
 * Composant de gestion d'upload de fichiers asynchrone sécurisé.
 *
 * Ce composant est piloté par le Form Type Symfony `FilesUploadJsType`.
 * Il gère :
 *  - la synchronisation entre les fichiers uploadés (IDs) et le champ hidden `fids`
 *  - l'affichage des miniatures (initiales + nouvelles)
 *  - le drag & drop
 *  - la suppression de fichiers liés
 *  - (option `with_description`) la saisie d'une description par fichier,
 *    stockée dans Files::$description (ex. : texte alternatif d'une image)
 *
 * ⚠️ Contrat avec le serveur :
 *  - Le champ hidden `fids` contient TOUJOURS un tableau JSON d'entiers (ex : "[1,2]" ou "[1]").
 *    (cohérent avec FilesUploadJsType::reverseTransformToModel qui fait json_decode)
 *  - La réponse de l'upload est un tableau d'objets :
 *    { id: number, fileName: string, thumbnail: string|null, url: string|null, ... }
 *  - Le token CSRF est envoyé dans le body sous `_token_csrf`.
 *  - Le `store_type` (public/private) est passé en query string.
 *  - Si `data-with-description="true"`, le hidden `.files-upload-js-descriptions`
 *    contient un objet JSON {"<fid>": "<description>"} limité aux fichiers liés
 *    (cohérent avec FilesUploadJsType::applyDescriptions).
 */
class uploadFiles {
    /**
     * @param {HTMLElement} containerFiles - Le conteneur racine du champ (data-controller="...").
     */
    constructor(containerFiles) {
        this.containerFiles = containerFiles;
        this.multiple = false;

        /** @type {number[]} */
        this.fids = [];

        /** @type {HTMLElement|null} */
        this.dropzone = null;

        /** @type {HTMLInputElement|null} */
        this.fileInput = null;

        /** @type {HTMLElement|null} */
        this.previewsContainer = null;

        /** @type {HTMLInputElement|null} */
        this.hiddenInput = null;

        this.typeOfFile = 'document';
        this.tokenCsrf = '';
        this.storeType = 'public';

        /** Saisie d'une description par fichier (option with_description). */
        this.withDescription = false;

        /** @type {HTMLInputElement|null} */
        this.descriptionsInput = null;

        /** @type {Record<string, string>} Descriptions indexées par fid. */
        this.descriptions = {};

        this.descriptionLabel = 'Texte alternatif';
        this.descriptionPlaceholder = '';

        // Table de hachage pour stocker les liaisons de fonctions d'événements
        // (nécessaire pour removeEventListener lors du destroy()).
        this.boundHandlers = new Map();
    }

    /**
     * Initialise le composant et monte les écouteurs.
     * @return {void}
     */
    build() {
        this.buildFieldsSelector();
        if (!this.fileInput || !this.dropzone || !this.hiddenInput) {
            console.error("Composant uploadFiles : Éléments DOM requis manquants.");
            return;
        }
        this.getValue();
        this.renderInitialPreviews();
        this.showBlockUpload();
        this.manageDragZone();
        this.uploadFiles();
    }

    /**
     * Extrait et mappe les références du DOM.
     *
     * ⚠️ `data-private-file` est une string ("true" / "false") car le Form Type
     * l'injecte via `$options['private_file'] ? 'true' : 'false'`.
     * On compare donc explicitement à "true" pour éviter que "false" (truthy en JS)
     * ne déclenche le mode privé.
     *
     * @private
     * @return {void}
     */
    buildFieldsSelector() {
        this.dropzone = this.containerFiles.querySelector("[data-upload-files-target='dropzone']");
        this.fileInput = this.containerFiles.querySelector("[data-upload-files-target='input']");
        this.previewsContainer = this.containerFiles.querySelector("[data-upload-files-target='previews']");
        this.hiddenInput = this.containerFiles.querySelector(".files-upload-js-input");
        this.typeOfFile = this.containerFiles.getAttribute("data-type") || 'document';
        this.tokenCsrf = this.containerFiles.getAttribute("data-csrf-token") || '';
        this.multiple = this.containerFiles.getAttribute("data-multiple") === "true";
        // ✅ Comparaison explicite à "true" (évite "false" truthy).
        this.storeType = this.containerFiles.getAttribute("data-private-file") === "true"
            ? "private"
            : "public";
        this.descriptionsInput = this.containerFiles.querySelector(".files-upload-js-descriptions");
        this.withDescription = this.containerFiles.getAttribute("data-with-description") === "true"
            && this.descriptionsInput !== null;
        this.descriptionLabel = this.containerFiles.getAttribute("data-description-label") || this.descriptionLabel;
        this.descriptionPlaceholder = this.containerFiles.getAttribute("data-description-placeholder") || '';
    }

    /**
     * Extrait les fids initiaux depuis le champ hidden.
     *
     * Le serveur envoie toujours du JSON (ex : "[1]" ou "[1,2]").
     * On garde un fallback pour l'ancien format scalaire ("1") au cas où
     * des données existantes n'auraient pas encore été migrées.
     *
     * @private
     * @return {number[]}
     */
    getValue() {
        if (!this.hiddenInput || !this.hiddenInput.value) {
            this.fids = [];
            return this.fids;
        }

        const value = this.hiddenInput.value.trim();

        if (value.startsWith('[') && value.endsWith(']')) {
            try {
                this.fids = JSON.parse(value)
                    .map((/** @type {any} */ id) => parseInt(id, 10))
                    .filter((/** @type {number} */ id) => !isNaN(id));
            } catch (e) {
                this.fids = [];
            }
        } else if (value !== '') {
            // Fallback : ancien format scalaire ("1").
            const singleId = parseInt(value, 10);
            this.fids = !isNaN(singleId) ? [singleId] : [];
        }

        this.getDescriptions();

        return this.fids;
    }

    /**
     * Extrait les descriptions initiales depuis le hidden `descriptions`.
     *
     * @private
     * @return {void}
     */
    getDescriptions() {
        this.descriptions = {};
        if (!this.withDescription || !this.descriptionsInput || !this.descriptionsInput.value) {
            return;
        }
        try {
            const parsed = JSON.parse(this.descriptionsInput.value);
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                Object.entries(parsed).forEach(([fid, text]) => {
                    if (typeof text === 'string') {
                        this.descriptions[String(parseInt(fid, 10))] = text;
                    }
                });
            }
        } catch (e) {
            this.descriptions = {};
        }
    }

    /**
     * Synchronise les descriptions vers le hidden `descriptions`,
     * en ne gardant que les fichiers actuellement liés.
     *
     * @private
     * @return {void}
     */
    setDescriptions() {
        if (!this.withDescription || !this.descriptionsInput) return;

        /** @type {Record<string, string>} */
        const linked = {};
        this.fids.forEach((fid) => {
            linked[String(fid)] = this.descriptions[String(fid)] ?? '';
        });
        this.descriptionsInput.value = JSON.stringify(linked);
        this.descriptionsInput.dispatchEvent(new Event("change", { bubbles: true }));
    }

    /**
     * Synchronise l'état local vers le champ hidden.
     *
     * ⚠️ Contrat serveur : le hidden contient TOUJOURS un tableau JSON,
     * même en mode simple (ex : "[1]"). C'est ce qu'attend
     * FilesUploadJsType::reverseTransformToModel() qui fait json_decode().
     *
     * @private
     * @return {void}
     */
    setValue() {
        if (!this.hiddenInput) return;

        if (this.fids.length === 0) {
            this.hiddenInput.value = "";
        } else if (this.multiple) {
            this.hiddenInput.value = JSON.stringify(this.fids);
        } else {
            // ✅ Mode simple : on envoie quand même un tableau JSON.
            this.hiddenInput.value = JSON.stringify([this.fids[0]]);
        }

        this.hiddenInput.dispatchEvent(new Event("change", { bubbles: true }));
    }

    /**
     * Rentre les miniatures initiales injectées par le serveur.
     *
     * Le serveur injecte `data-previews` sur le container :
     *   [{ id: 1, name: "photo.jpg", thumbnail: "/media/cache/..." }, ...]
     *
     * @private
     * @return {void}
     */
    renderInitialPreviews() {
        const previewsDataAttr = this.containerFiles.getAttribute('data-previews');
        if (!previewsDataAttr || !this.previewsContainer) return;

        try {
            const initialFiles = JSON.parse(previewsDataAttr);
            if (Array.isArray(initialFiles)) {
                initialFiles.forEach(file => {
                    const id = parseInt(file.id, 10);
                    if (!isNaN(id)) {
                        // Le hidden `descriptions` (valeur soumise) prime sur la valeur initiale.
                        const key = String(id);
                        if (!(key in this.descriptions)) {
                            this.descriptions[key] = typeof file.description === 'string' ? file.description : '';
                        }
                        this.appendPreviewDOM(id, file.name, file.thumbnail, this.descriptions[key]);
                    }
                });
            }
        } catch (e) {
            console.error("Erreur d'initialisation des miniatures :", e);
        }
    }

    /**
     * Ajoute un identifiant de fichier de manière sécurisée.
     *
     * En mode simple, l'ancienne miniature est retirée du DOM avant
     * d'ajouter la nouvelle (une seule preview visible).
     *
     * @param {number|string} fid
     * @return {void}
     */
    addFile(fid) {
        const id = parseInt(fid, 10);
        if (isNaN(id)) return;

        if (this.multiple) {
            if (!this.fids.includes(id)) {
                this.fids.push(id);
            }
        } else {
            // Mode simple : on supprime l'ancienne miniature s'il y en a une.
            if (this.fids.length > 0 && this.previewsContainer) {
                const oldPreview = this.previewsContainer.querySelector(`[data-fid="${this.fids[0]}"]`);
                if (oldPreview) oldPreview.remove();
                delete this.descriptions[String(this.fids[0])];
            }
            this.fids = [id];
        }
        if (!(String(id) in this.descriptions)) {
            this.descriptions[String(id)] = '';
        }
        this.setValue();
        this.setDescriptions();
        this.showBlockUpload();
    }

    /**
     * Supprime un identifiant de fichier et met à jour l'interface.
     *
     * @param {number|string} fid
     * @return {void}
     */
    removeFile(fid) {
        const id = parseInt(fid, 10);
        if (isNaN(id)) return;

        this.fids = this.fids.filter((value) => value !== id);
        delete this.descriptions[String(id)];

        this.setValue();
        this.setDescriptions();
        this.showBlockUpload();

        if (this.previewsContainer) {
            const preview = this.previewsContainer.querySelector(`[data-fid="${id}"]`);
            if (preview) {
                preview.remove();
            }
        }
    }

    /**
     * Alterne l'affichage de la dropzone (Tailwind CSS).
     *
     * En mode simple, la dropzone est masquée dès qu'un fichier est lié.
     * En mode multiple, elle reste toujours visible.
     *
     * @return {void}
     */
    showBlockUpload() {
        if (!this.dropzone) return;

        if (!this.multiple && this.fids.length > 0) {
            this.dropzone.classList.replace("flex", "hidden");
        } else {
            this.dropzone.classList.replace("hidden", "flex");
        }
    }

    /**
     * Enregistre un écouteur et stocke sa référence pour le nettoyage futur.
     *
     * @private
     * @param {EventTarget} target
     * @param {string} type
     * @param {Function} callback
     */
    _addEventListener(target, type, callback) {
        const bound = callback.bind(this);
        target.addEventListener(type, bound);
        if (!this.boundHandlers.has(target)) {
            this.boundHandlers.set(target, []);
        }
        this.boundHandlers.get(target).push({ type, bound });
    }

    /**
     * Gère les événements de Drag & Drop sur la zone ciblée.
     *
     * @private
     * @return {void}
     */
    manageDragZone() {
        if (!this.dropzone || !this.fileInput) return;

        this._addEventListener(this.dropzone, "dragover", (/** @type {DragEvent} */ e) => {
            e.preventDefault();
            this.dropzone?.classList.replace('border-slate-300', 'border-indigo-500');
            this.dropzone?.classList.add('bg-slate-100', 'dark:bg-slate-900');
        });

        const resetDragStyles = (/** @type {DragEvent} */ e) => {
            e.preventDefault();
            this.dropzone?.classList.replace('border-indigo-500', 'border-slate-300');
            this.dropzone?.classList.remove('bg-slate-100', 'dark:bg-slate-900');
        };

        this._addEventListener(this.dropzone, "dragleave", resetDragStyles);

        this._addEventListener(this.dropzone, "drop", (/** @type {DragEvent} */ e) => {
            resetDragStyles(e);
            const files = e.dataTransfer?.files;
            if (files && files.length && this.fileInput) {
                this.fileInput.files = files;
                this.fileInput.dispatchEvent(new Event("change", { bubbles: true }));
            }
        });

        this._addEventListener(this.dropzone, "click", (/** @type {MouseEvent} */ e) => {
            // Ne pas déclencher si le clic provient du bouton supprimer d'une preview.
            if (e.target instanceof HTMLElement && e.target.closest('button[data-action="remove"]')) {
                return;
            }
            this.fileInput?.click();
        });
    }

    /**
     * Intercepte les changements sur l'input file pour exécuter l'upload.
     *
     * ⚠️ La réponse serveur utilise la clé `fileName` (pas `originalName`),
     * car FileAccessService::formatFileData() retourne :
     *   'fileName' => $file->getOriginalName() ?? $file->getFileName()
     *
     * @private
     * @return {void}
     */
    uploadFiles() {
        if (!this.fileInput) return;

        this._addEventListener(this.fileInput, "change", (/** @type {Event} */ e) => {
            const target = e.target;
            if (!(target instanceof HTMLInputElement)) return;

            const files = target.files;
            if (!files || files.length === 0) return;

            const entities = Array.from(files).map((file) => ({
                file: file,
                type: this.typeOfFile
            }));

            requestAxios.postEntites(
                "/file-uploader-bundle/upload/files?store_type=" + this.storeType,
                entities,
                {},
                this.tokenCsrf
            )
                .then((result) => {
                    if (result && result.data && Array.isArray(result.data)) {
                        result.data.forEach((entityFile) => {
                            const fid = parseInt(entityFile.id, 10);
                            if (!isNaN(fid)) {
                                this.addFile(fid);
                                // ✅ Utiliser entityFile.fileName (pas originalName).
                                this.appendPreviewDOM(
                                    fid,
                                    entityFile.fileName || 'Fichier',
                                    entityFile.thumbnail
                                );
                            }
                        });
                    }
                })
                .catch((error) => {
                    console.error("Erreur lors de l'upload d'entités :", error);
                });
        });
    }

    /**
     * Construit et insère dynamiquement le DOM d'une miniature (Tailwind).
     *
     * @private
     * @param {number} fid
     * @param {string} name
     * @param {string} thumbnailUrl
     * @param {string} [description] - Description initiale (option with_description).
     * @return {void}
     */
    appendPreviewDOM(fid, name, thumbnailUrl, description = '') {
        if (!this.previewsContainer) return;

        const previewDiv = document.createElement("div");
        previewDiv.className = "relative group/preview w-24 h-24 rounded-xl overflow-hidden border border-slate-200 dark:border-slate-800 bg-slate-100 shadow-sm animate-fade-in";
        // Sans description, la miniature est l'élément racine identifié par data-fid.
        if (!this.withDescription) {
            previewDiv.setAttribute("data-fid", fid.toString());
        }

        const img = document.createElement("img");
        img.src = thumbnailUrl;
        img.className = "w-full h-full object-cover";
        img.alt = name;
        img.title = name;

        const button = document.createElement("button");
        button.type = "button";
        button.setAttribute("data-action", "remove");
        button.setAttribute("data-fid", fid.toString());
        button.className = "absolute top-1 right-1 p-1 rounded-full bg-rose-500 hover:bg-rose-600 text-white shadow-md opacity-0 group-hover/preview:opacity-100 focus:opacity-100 transition-opacity duration-150 ease-in-out cursor-pointer";
        button.title = "Supprimer le fichier";

        // SVG minimaliste et accessible.
        button.innerHTML = `
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2.5" stroke="currentColor" class="w-3.5 h-3.5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" />
            </svg>
        `;
        this._addEventListener(button, "click", (/** @type {MouseEvent} */ event) => {
            event.preventDefault();
            event.stopPropagation();
            this.removeFile(fid);
        });

        previewDiv.appendChild(img);
        previewDiv.appendChild(button);

        if (!this.withDescription) {
            this.previewsContainer.appendChild(previewDiv);
            return;
        }

        // Avec description : miniature + champ texte, regroupés dans un wrapper.
        const wrapper = document.createElement("div");
        wrapper.className = "flex flex-col gap-1 w-40";
        wrapper.setAttribute("data-fid", fid.toString());

        const inputId = `${this.hiddenInput?.id || 'files-upload-js'}_description_${fid}`;
        const label = document.createElement("label");
        label.htmlFor = inputId;
        label.className = "text-xs font-medium text-slate-600 dark:text-slate-400";
        label.textContent = this.descriptionLabel;

        const input = document.createElement("input");
        input.type = "text";
        input.id = inputId;
        input.maxLength = 255;
        input.value = description || '';
        input.placeholder = this.descriptionPlaceholder;
        input.className = "w-full rounded-md border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 px-2 py-1 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-500";
        this._addEventListener(input, "input", () => {
            this.descriptions[String(fid)] = input.value;
            this.setDescriptions();
        });

        wrapper.appendChild(previewDiv);
        wrapper.appendChild(label);
        wrapper.appendChild(input);
        this.previewsContainer.appendChild(wrapper);
    }

    /**
     * Nettoie les écouteurs d'événements du DOM lors de la déconnexion
     * (évite les fuites de mémoire).
     *
     * @return {void}
     */
    destroy() {
        this.boundHandlers.forEach((listeners, target) => {
            listeners.forEach(({ type, bound }) => {
                target.removeEventListener(type, bound);
            });
        });
        this.boundHandlers.clear();
        this.fids = [];
        this.descriptions = {};
    }
}

export default uploadFiles;