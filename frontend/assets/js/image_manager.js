// ImageManager - Vanilla JS Client-side 1:1 Image Cropper & Compressor
// Automatically handles camera/gallery uploads, interactive crop viewport with slider zoom,
// live webcam capture on PC, and outputs optimized 500x500 JPEG Blobs/Files for multipart/form-data uploads.

const ImageManager = {
    // Inject the CSS styles for the crop & webcam modal dynamically
    _injectStyles() {
        if (document.getElementById('image-manager-styles')) return;
        const style = document.createElement('style');
        style.id = 'image-manager-styles';
        style.textContent = `
            .im-modal {
                position: fixed;
                top: 0; left: 0; width: 100%; height: 100%;
                background: rgba(0, 0, 0, 0.75);
                display: flex; align-items: center; justify-content: center;
                z-index: 10000;
                opacity: 0; transition: opacity 0.3s ease;
                pointer-events: none;
                font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
                padding: 12px;
                box-sizing: border-box;
            }
            .im-modal.show {
                opacity: 1;
                pointer-events: auto;
            }
            .im-dialog {
                background: #ffffff;
                border-radius: 16px;
                width: 100%; max-width: 360px;
                padding: 20px;
                box-shadow: 0 10px 25px rgba(0,0,0,0.25);
                transform: scale(0.9); transition: transform 0.3s ease;
                display: flex; flex-direction: column; align-items: center;
                box-sizing: border-box;
            }
            .im-modal.show .im-dialog {
                transform: scale(1);
            }
            .im-title {
                font-size: 18px; font-weight: 600; color: #1a1a1a;
                margin-bottom: 14px; text-align: center; width: 100%;
            }
            .im-viewport-container {
                position: relative;
                width: 280px; height: 280px;
                background: #f0f2f5;
                border-radius: 12px;
                overflow: hidden;
                border: 2px solid #e4e6eb;
                box-sizing: border-box;
                touch-action: none;
                -webkit-user-select: none;
                user-select: none;
            }
            .im-webcam-viewport {
                position: relative;
                width: 280px; height: 280px;
                background: #000000;
                border-radius: 12px;
                overflow: hidden;
                border: 2px solid #e4e6eb;
                box-sizing: border-box;
                display: flex; align-items: center; justify-content: center;
            }
            .im-webcam-video {
                width: 100%; height: 100%;
                object-fit: cover;
            }
            .im-image-to-crop {
                position: absolute;
                top: 0; left: 0;
                cursor: move;
                user-select: none;
                -webkit-user-drag: none;
                -webkit-touch-callout: none;
                touch-action: none;
                max-width: none !important;
                max-height: none !important;
                transform-origin: 0 0;
            }
            .im-overlay {
                position: absolute;
                top: 0; left: 0; width: 100%; height: 100%;
                border: 3px solid #3b82f6;
                box-sizing: border-box;
                pointer-events: none;
                border-radius: 10px;
                box-shadow: inset 0 0 0 1000px rgba(0,0,0,0.3);
            }
            .im-controls {
                width: 100%;
                margin: 16px 0;
                display: flex; flex-direction: column; gap: 8px;
            }
            .im-zoom-row {
                display: flex; align-items: center; gap: 12px;
                justify-content: center;
                font-size: 13px;
                color: #4b5563;
            }
            .im-slider {
                flex: 1;
                height: 6px;
                -webkit-appearance: none;
                background: #e5e7eb;
                border-radius: 3px;
                outline: none;
            }
            .im-slider::-webkit-slider-thumb {
                -webkit-appearance: none;
                width: 18px; height: 18px;
                border-radius: 50%;
                background: #3b82f6;
                cursor: pointer;
                transition: transform 0.1s;
                border: none;
            }
            .im-slider::-webkit-slider-thumb:hover {
                transform: scale(1.2);
            }
            .im-buttons {
                display: flex; gap: 12px; width: 100%; margin-top: 12px;
            }
            .im-btn {
                flex: 1; padding: 12px;
                border: none; border-radius: 8px;
                font-size: 14px; font-weight: 600;
                cursor: pointer; transition: background 0.2s;
                text-align: center;
            }
            .im-btn-cancel {
                background: #f3f4f6; color: #374151;
            }
            .im-btn-cancel:hover { background: #e5e7eb; }
            .im-btn-save {
                background: #A93720; color: #ffffff;
            }
            .im-btn-save:hover { background: #832A1B; }

            @media (max-width: 340px) {
                .im-viewport-container, .im-webcam-viewport {
                    width: 240px; height: 240px;
                }
            }
        `;
        document.head.appendChild(style);
    },

    // Create the crop modal element dynamically
    _createModal() {
        this._injectStyles();
        let modal = document.getElementById('im-crop-modal');
        if (modal) return modal;

        modal = document.createElement('div');
        modal.id = 'im-crop-modal';
        modal.className = 'im-modal';
        modal.innerHTML = `
            <div class="im-dialog">
                <div class="im-title">Recortar Imagen</div>
                <div class="im-viewport-container">
                    <img class="im-image-to-crop" id="im-crop-img" src="" alt="Recortar">
                    <div class="im-overlay"></div>
                </div>
                <div class="im-controls">
                    <div class="im-zoom-row">
                        <span>Min</span>
                        <input type="range" class="im-slider" id="im-zoom-slider" min="1" max="3" step="0.01" value="1">
                        <span>Max</span>
                    </div>
                </div>
                <div class="im-buttons">
                    <button class="im-btn im-btn-cancel" id="im-btn-cancel">Cancelar</button>
                    <button class="im-btn im-btn-save" id="im-btn-save">Guardar</button>
                </div>
            </div>
        `;
        document.body.appendChild(modal);
        return modal;
    },

    // Create webcam capture modal dynamically for PC
    _createWebcamModal() {
        this._injectStyles();
        let modal = document.getElementById('im-webcam-modal');
        if (modal) return modal;

        modal = document.createElement('div');
        modal.id = 'im-webcam-modal';
        modal.className = 'im-modal';
        modal.innerHTML = `
            <div class="im-dialog">
                <div class="im-title">📷 Tomar Fotografía</div>
                <div class="im-webcam-viewport">
                    <video id="im-webcam-video" class="im-webcam-video" autoplay playsinline muted></video>
                </div>
                <div class="im-buttons">
                    <button class="im-btn im-btn-cancel" id="im-webcam-cancel">Cancelar</button>
                    <button class="im-btn im-btn-save" id="im-webcam-capture">Capturar</button>
                </div>
            </div>
        `;
        document.body.appendChild(modal);
        return modal;
    },

    // Detect if current user agent is mobile/tablet
    _isMobileOrTablet() {
        const ua = navigator.userAgent || '';
        const isMobileUA = /Android|webOS|iPhone|iPad|iPod|BlackBerry|IEMobile|Opera Mini|Mobile|Tablet/i.test(ua);
        const isTouchMac = navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1;
        return isMobileUA || isTouchMac || (window.innerWidth < 992 && 'ontouchstart' in window);
    },

    // ACTION 1: Take Photo (Camera directly on Mobile/Tablet, Webcam modal on PC)
    takePhoto() {
        if (this._isMobileOrTablet()) {
            return this._openNativePicker(true);
        } else {
            return this._openWebcamCapture();
        }
    },

    // ACTION 2: Select from Gallery/Files
    selectFromGallery() {
        return this._openNativePicker(false);
    },

    // Legacy method pointing to selectFromGallery
    selectAndCrop() {
        return this.selectFromGallery();
    },

    // Open file input natively with or without capture attribute
    _openNativePicker(useCamera = false) {
        return new Promise((resolve, reject) => {
            const input = document.createElement('input');
            input.type = 'file';
            input.accept = 'image/*,image/jpeg,image/png,image/webp';
            if (useCamera) {
                input.setAttribute('capture', 'environment');
            }
            input.style.display = 'none';

            const cleanup = () => {
                if (input.parentNode) {
                    input.parentNode.removeChild(input);
                }
            };

            input.onchange = (e) => {
                const file = e.target.files && e.target.files[0];
                cleanup();
                if (!file) {
                    reject('No se seleccionó ningún archivo');
                    return;
                }

                const reader = new FileReader();
                reader.onload = (event) => {
                    this._openCropModal(event.target.result, file.name)
                        .then(resolve)
                        .catch(reject);
                };
                reader.onerror = () => {
                    reject('Error al leer la imagen seleccionada');
                };
                reader.readAsDataURL(file);
            };

            document.body.appendChild(input);

            const onFocus = () => {
                window.removeEventListener('focus', onFocus);
                setTimeout(() => {
                    if (input.parentNode && (!input.files || input.files.length === 0)) {
                        cleanup();
                    }
                }, 500);
            };
            window.addEventListener('focus', onFocus);

            input.click();
        });
    },

    // Open Webcam Modal for PC
    _openWebcamCapture() {
        return new Promise((resolve, reject) => {
            if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
                const msg = 'No se detectó ninguna cámara disponible en este dispositivo.';
                if (typeof UI !== 'undefined' && UI.showToast) {
                    UI.showToast(msg, 'warning');
                } else {
                    alert(msg);
                }
                reject(msg);
                return;
            }

            const modal = this._createWebcamModal();
            const video = modal.querySelector('#im-webcam-video');
            const btnCancel = modal.querySelector('#im-webcam-cancel');
            const btnCapture = modal.querySelector('#im-webcam-capture');

            let mediaStream = null;

            const stopStream = () => {
                if (mediaStream) {
                    mediaStream.getTracks().forEach(track => track.stop());
                    mediaStream = null;
                }
                modal.classList.remove('show');
            };

            btnCancel.onclick = () => {
                stopStream();
                reject('Captura de cámara cancelada');
            };

            navigator.mediaDevices.getUserMedia({
                video: { width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: 'user' }
            }).then(stream => {
                mediaStream = stream;
                video.srcObject = stream;
                video.play();
                modal.classList.add('show');

                btnCapture.onclick = () => {
                    const canvas = document.createElement('canvas');
                    canvas.width = video.videoWidth || 640;
                    canvas.height = video.videoHeight || 480;
                    const ctx = canvas.getContext('2d');
                    ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
                    
                    const dataUrl = canvas.toDataURL('image/jpeg', 0.9);
                    stopStream();

                    this._openCropModal(dataUrl, 'foto_camara.jpg')
                        .then(resolve)
                        .catch(reject);
                };
            }).catch(err => {
                console.warn('Error accediendo a la cámara:', err);
                const msg = 'No se detectó ninguna cámara disponible en este dispositivo.';
                if (typeof UI !== 'undefined' && UI.showToast) {
                    UI.showToast(msg, 'warning');
                } else {
                    alert(msg);
                }
                stopStream();
                reject(msg);
            });
        });
    },

    // Open crop modal and manage the cropping interactions
    _openCropModal(imgSrc, originalName) {
        return new Promise((resolve, reject) => {
            const modal = this._createModal();
            const img = modal.querySelector('#im-crop-img');
            const slider = modal.querySelector('#im-zoom-slider');
            const btnCancel = modal.querySelector('#im-btn-cancel');
            const btnSave = modal.querySelector('#im-btn-save');

            img.src = imgSrc;
            slider.value = 1;

            let currentScale = 1;
            let imgX = 0;
            let imgY = 0;
            let isDragging = false;
            let startX, startY;
            let naturalW = 0;
            let naturalH = 0;
            let baseScale = 1;

            const viewportContainer = modal.querySelector('.im-viewport-container');
            const viewportSize = viewportContainer.clientWidth || 280;

            const updateTransform = () => {
                const scale = baseScale * currentScale;
                img.style.transform = `translate(${imgX}px, ${imgY}px) scale(${scale})`;
            };

            img.onload = () => {
                naturalW = img.naturalWidth;
                naturalH = img.naturalHeight;

                baseScale = Math.max(viewportSize / naturalW, viewportSize / naturalH);
                
                imgX = (viewportSize - naturalW * baseScale) / 2;
                imgY = (viewportSize - naturalH * baseScale) / 2;
                currentScale = 1;

                updateTransform();
                modal.classList.add('show');
            };

            slider.oninput = () => {
                const oldScale = baseScale * currentScale;
                currentScale = parseFloat(slider.value);
                const newScale = baseScale * currentScale;

                const centerOffset = viewportSize / 2;
                imgX = centerOffset - (centerOffset - imgX) * (newScale / oldScale);
                imgY = centerOffset - (centerOffset - imgY) * (newScale / oldScale);

                constrainBounds();
                updateTransform();
            };

            const constrainBounds = () => {
                const scale = baseScale * currentScale;
                const minX = viewportSize - naturalW * scale;
                const minY = viewportSize - naturalH * scale;

                if (imgX > 0) imgX = 0;
                if (imgY > 0) imgY = 0;
                if (imgX < minX) imgX = minX;
                if (imgY < minY) imgY = minY;
            };

            const startDrag = (x, y) => {
                isDragging = true;
                startX = x - imgX;
                startY = y - imgY;
            };

            const doDrag = (x, y) => {
                if (!isDragging) return;
                imgX = x - startX;
                imgY = y - startY;
                constrainBounds();
                updateTransform();
            };

            const endDrag = () => {
                isDragging = false;
            };

            img.onmousedown = (e) => {
                e.preventDefault();
                startDrag(e.clientX, e.clientY);
            };
            window.onmousemove = (e) => {
                if (isDragging) {
                    doDrag(e.clientX, e.clientY);
                }
            };
            window.onmouseup = () => endDrag();

            img.ontouchstart = (e) => {
                if (e.touches.length === 1) {
                    startDrag(e.touches[0].clientX, e.touches[0].clientY);
                }
            };
            img.ontouchmove = (e) => {
                if (isDragging && e.touches.length === 1) {
                    if (e.cancelable) e.preventDefault();
                    doDrag(e.touches[0].clientX, e.touches[0].clientY);
                }
            };
            img.ontouchend = () => endDrag();
            img.ontouchcancel = () => endDrag();

            const closeModal = () => {
                modal.classList.remove('show');
                window.onmousemove = null;
                window.onmouseup = null;
            };

            btnCancel.onclick = () => {
                closeModal();
                reject('Recorte cancelado');
            };

            btnSave.onclick = () => {
                const canvas = document.createElement('canvas');
                canvas.width = 500;
                canvas.height = 500;
                const ctx = canvas.getContext('2d');

                const scale = baseScale * currentScale;
                
                const xOrig = -imgX / scale;
                const yOrig = -imgY / scale;
                const wOrig = viewportSize / scale;
                const hOrig = viewportSize / scale;

                ctx.drawImage(
                    img,
                    xOrig, yOrig, wOrig, hOrig,
                    0, 0, 500, 500
                );

                canvas.toBlob((blob) => {
                    const cleanName = (originalName || 'foto.jpg').replace(/\.[^/.]+$/, "") + "_cropped.jpg";
                    const croppedFile = new File([blob], cleanName, { type: 'image/jpeg', lastModified: Date.now() });
                    closeModal();
                    resolve(croppedFile);
                }, 'image/jpeg', 0.8);
            };
        });
    }
};


