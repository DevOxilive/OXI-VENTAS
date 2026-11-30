<script setup>
import { useForm } from "@inertiajs/vue3";
import { watch, computed, ref, onBeforeUnmount } from "vue";
import GlobalModal from "@/Components/Modales/GlobalModal.vue";
import InputField from "@/Components/Forms/InputField.vue";
import SelectionCheckboxCard from "@/Components/Forms/SelectionCheckboxCard.vue";
import SelectField from "@/Components/Forms/SelectField.vue";
import ActionIconButton from "@/Components/Forms/ActionIconButton.vue";
import ToggleSwitch from "@/Components/Forms/ToggleSwitch.vue";
import { getProductModalConfig } from "@/config/ModalConfigs/productModalConfig";
import {
  ToastAlert,
  ErrorAlert,
} from "@/Components/Modales/UniversalActionModal";
import { localDateInput } from "@/utils/localDate";

const props = defineProps({
  mode: String,
  product: Object,
  branch: Object,

  categoriesDB: {
    type: Array,
    default: () => [],
  },
  productDepartmentsDB: {
    type: Array,
    default: () => [],
  },
  branchesDB: {
    type: Array,
    default: () => [],
  },
  canManagePricing: {
    type: Boolean,
    default: false,
  },
});

const emit = defineEmits(["close"]);
const form = useForm({
  barcodes: [""],
  branch_ids: [],
  inventory_unit: "pza",
  has_box_presentation: false,
  has_package_presentation: false,
  pieces_per_box: "",
  pieces_per_package: "",
  packages_per_box: "",
  name: "",
  search_aliases: [""],
  min_stock: 0,
  product_department_id: "",
  category_id: "",
  category_name: "",
  cost_per_piece: "",
  sale_price_per_piece: "",
  cost_per_box: "",
  sale_price_per_box: "",
  cost_per_package: "",
  sale_price_per_package: "",
  piece_pricing_mode: "manual",
  box_pricing_mode: "manual",
  piece_margin_percentage: "",
  box_margin_percentage: "",
  allow_low_margin: false,
  entry_date: localDateInput(),
  active: true,
  image: null,
  quantity: null,
  kilos: null,
  grams: null,
  record_version: "",
  catalog_version: null,
});
const activeStep = ref(1);
const modalSections = [
  { id: 1, label: "Datos y precios" },
  { id: 2, label: "Sucursales activas" },
];
const fileInput = ref(null);
const isDragActive = ref(false);
const filePreviewUrl = ref(null);
const galleryImages = ref([]);
const originalGallery = ref('');
const activeGalleryIndex = ref(0);
const isEditingGalleryOrder = ref(false);
const draggedGalleryIndex = ref(null);
const pendingFormSnapshot = ref(null);
const MAX_PRODUCT_IMAGES = 8;
const ACCEPTED_IMAGE_TYPES = ["image/jpeg", "image/png", "image/webp"];

function parseDecimal(value) {
  if (value === null || value === undefined || value === "") return null;

  const parsed = Number(value);

  return Number.isFinite(parsed) ? parsed : null;
}

function formatDecimal(value) {
  if (!Number.isFinite(value)) return "";

  const rounded = Math.round(value * 100) / 100;

  return rounded.toFixed(2).replace(/\.?0+$/, "");
}

function displayDecimal(value) {
  if (value === null || value === undefined || value === "") return "";

  return String(value).replace(/(\.\d*?)0+$/, "$1").replace(/\.$/, "");
}

function minimumStockFactor(product = form) {
  if ((product.inventory_unit ?? product.unit) === "kg") return 1;

  if (Boolean(product.has_box_presentation) && Number(product.pieces_per_box) >= 2) {
    return Number(product.pieces_per_box);
  }

  if (Boolean(product.has_package_presentation) && Number(product.pieces_per_package) >= 2) {
    return Number(product.pieces_per_package);
  }

  return 1;
}

const minimumStockPresentationLabel = computed(() => {
  if (form.inventory_unit === "kg") return "kg";
  if (form.has_box_presentation) return "cajas";
  if (form.has_package_presentation) return "paquetes";
  return "pzas";
});

function initializePricingFields() {
  const product = props.mode === "create" ? null : props.product;
  for (const presentation of ["piece", "box"]) {
    form[`${presentation}_pricing_mode`] = product?.[`${presentation}_pricing_mode`] ?? "manual";
    form[`${presentation}_margin_percentage`] = product?.[`${presentation}_margin_percentage`] ?? "";
  }
}

function actualMargin(presentation) {
  const cost = parseDecimal(form[`cost_per_${presentation}`]);
  const price = parseDecimal(form[`sale_price_per_${presentation}`]);
  return cost > 0 && price !== null ? ((price - cost) / cost) * 100 : null;
}

function displayedMargin(presentation) {
  if (form[`${presentation}_pricing_mode`] === "percentage") {
    return form[`${presentation}_margin_percentage`];
  }
  const margin = actualMargin(presentation);
  return margin === null ? "" : formatDecimal(margin);
}

function syncPresentationPrice(presentation) {
  if (props.mode === "view" || !props.canManagePricing) return;
  if (form[`${presentation}_pricing_mode`] !== "percentage") return;
  const cost = parseDecimal(form[`cost_per_${presentation}`]);
  const margin = parseDecimal(form[`${presentation}_margin_percentage`]);
  if (cost === 0) {
    form[`${presentation}_pricing_mode`] = "manual";
    form[`${presentation}_margin_percentage`] = "";
    return;
  }
  if (cost > 0 && margin !== null) {
    form[`sale_price_per_${presentation}`] = formatDecimal(cost * (1 + margin / 100));
  }
}

function handlePresentationMargin(presentation, value) {
  form[`${presentation}_margin_percentage`] = value;
  form[`${presentation}_pricing_mode`] = "percentage";
  syncPresentationPrice(presentation);
}

function handlePresentationSalePrice(presentation, value) {
  form[`${presentation}_pricing_mode`] = "manual";
  form[`${presentation}_margin_percentage`] = "";
  form[`sale_price_per_${presentation}`] = value;
}

function barcodeFieldError(index) {
  return form.errors[`barcodes.${index}`] || (index === 0 ? form.errors.barcodes : null);
}

function clearBarcodeError(index) {
  form.clearErrors(`barcodes.${index}`);

  if (index === 0) {
    form.clearErrors("barcodes");
  }
}

function searchAliasFieldError(index) {
  return form.errors[`search_aliases.${index}`]
    || (index === 0 ? form.errors.search_aliases : null);
}

function clearSearchAliasError(index) {
  form.clearErrors(`search_aliases.${index}`);

  if (index === 0) {
    form.clearErrors("search_aliases");
  }
}

function addSearchAlias() {
  if (form.search_aliases.length >= 30) {
    form.setError("search_aliases", "Puedes registrar hasta 30 alias por producto.");
    return;
  }

  form.search_aliases.push("");
  form.clearErrors("search_aliases");
}

function removeSearchAlias(index) {
  if (form.search_aliases.length === 1) return;

  form.search_aliases.splice(index, 1);
  form.clearErrors("search_aliases", `search_aliases.${index}`);
}

function clearFieldErrors(...fields) {
  form.clearErrors(...fields);
}

function hasServerErrors() {
  return Object.keys(form.errors || {}).length > 0;
}

function captureFormSnapshot() {
  return {
    barcodes: [...form.barcodes],
    branch_ids: [...form.branch_ids],
    inventory_unit: form.inventory_unit,
    has_box_presentation: form.has_box_presentation,
    has_package_presentation: form.has_package_presentation,
    pieces_per_box: form.pieces_per_box,
    pieces_per_package: form.pieces_per_package,
    packages_per_box: form.packages_per_box,
    name: form.name,
    search_aliases: [...form.search_aliases],
    min_stock: form.min_stock,
    product_department_id: form.product_department_id,
    category_id: form.category_id,
    category_name: form.category_name,
    cost_per_piece: form.cost_per_piece,
    sale_price_per_piece: form.sale_price_per_piece,
    cost_per_box: form.cost_per_box,
    sale_price_per_box: form.sale_price_per_box,
    cost_per_package: form.cost_per_package,
    sale_price_per_package: form.sale_price_per_package,
    allow_low_margin: form.allow_low_margin,
    entry_date: form.entry_date,
    active: form.active,
    image: form.image,
    quantity: form.quantity,
    kilos: form.kilos,
    grams: form.grams,
    liters: form.liters,
    record_version: form.record_version,
    catalog_version: form.catalog_version,
    piece_pricing_mode: form.piece_pricing_mode,
    box_pricing_mode: form.box_pricing_mode,
    piece_margin_percentage: form.piece_margin_percentage,
    box_margin_percentage: form.box_margin_percentage,
    activeStep: activeStep.value,
  };
}

function restoreFormSnapshot(snapshot) {
  if (!snapshot) return;

  form.barcodes = [...snapshot.barcodes];
  form.branch_ids = [...snapshot.branch_ids];
  form.inventory_unit = snapshot.inventory_unit;
  form.has_box_presentation = snapshot.has_box_presentation;
  form.has_package_presentation = snapshot.has_package_presentation;
  form.pieces_per_box = snapshot.pieces_per_box;
  form.pieces_per_package = snapshot.pieces_per_package;
  form.packages_per_box = snapshot.packages_per_box;
  form.name = snapshot.name;
  form.search_aliases = [...snapshot.search_aliases];
  form.min_stock = snapshot.min_stock;
  form.product_department_id = snapshot.product_department_id;
  form.category_id = snapshot.category_id;
  form.category_name = snapshot.category_name;
  form.cost_per_piece = snapshot.cost_per_piece;
  form.sale_price_per_piece = snapshot.sale_price_per_piece;
  form.cost_per_box = snapshot.cost_per_box;
  form.sale_price_per_box = snapshot.sale_price_per_box;
  form.cost_per_package = snapshot.cost_per_package;
  form.sale_price_per_package = snapshot.sale_price_per_package;
  form.allow_low_margin = snapshot.allow_low_margin;
  form.entry_date = snapshot.entry_date;
  form.active = snapshot.active;
  form.image = snapshot.image;
  form.quantity = snapshot.quantity;
  form.kilos = snapshot.kilos;
  form.grams = snapshot.grams;
  form.liters = snapshot.liters;
  form.record_version = snapshot.record_version;
  form.catalog_version = snapshot.catalog_version;

  form.piece_pricing_mode = snapshot.piece_pricing_mode;
  form.box_pricing_mode = snapshot.box_pricing_mode;
  form.piece_margin_percentage = snapshot.piece_margin_percentage;
  form.box_margin_percentage = snapshot.box_margin_percentage;
  activeStep.value = snapshot.activeStep;
}

watch(
  () => props.product,
  (product) => {
    if (props.mode === "create" || form.processing || hasServerErrors()) return;

    form.reset();
    activeStep.value = 1;

    if (!product) return;

    form.barcodes = product.barcodes?.length
      ? [...product.barcodes]
      : [product.barcode ?? ""];

    form.inventory_unit = product.inventory_unit ?? (product.unit === "kg" ? "kg" : "pza");
    form.has_box_presentation = Boolean(product.has_box_presentation ?? product.unit === "cj");
    form.has_package_presentation = Boolean(product.has_package_presentation);
    form.pieces_per_box = product.pieces_per_box ?? "";
    form.pieces_per_package = product.pieces_per_package ?? "";
    form.packages_per_box = product.packages_per_box ?? "";
    form.name = product.name ?? "";
    form.search_aliases = product.search_aliases?.length
      ? [...product.search_aliases]
      : [""];
    form.branch_ids = product?.branch_ids?.length
      ? product.branch_ids.map(Number)
      : [product.branch_id].filter(Boolean).map(Number);
    ensureCurrentBranchSelected();

    form.min_stock = displayDecimal(Number(product.min_stock ?? 0) / minimumStockFactor(product));
    form.product_department_id = product.product_department_id ?? "";
    form.category_id = product.category_id ?? "";
    form.category_name = "";
    form.cost_per_piece = product.cost_per_piece ?? product.cost ?? "";
    form.sale_price_per_piece = product.sale_price_per_piece ?? product.price ?? "";
    form.cost_per_box = product.cost_per_box ?? "";
    form.sale_price_per_box = product.sale_price_per_box ?? "";
    form.cost_per_package = product.cost_per_package ?? "";
    form.sale_price_per_package = product.sale_price_per_package ?? "";
    form.entry_date =
      product.entry_date ?? localDateInput();
    form.active = true;
    form.image = product.image ?? null;
    initializeImageGallery(product);
    form.record_version = product.record_version ?? "";
    form.catalog_version = product.catalog_version ?? null;

    form.quantity = product.quantity ?? null;
    form.kilos = product.kilos ?? null;
    form.liters = product.liters ?? null;
    initializePricingFields();
  },
  { immediate: true }
);

const units = [
  { label: "Pieza", value: "pza" },
  { label: "Kilogramo", value: "kg" },
];

const isKilogramUnit = computed(() => form.inventory_unit === "kg");
const hasBoxPresentation = computed(() => Boolean(form.has_box_presentation));
const enabledPresentations = computed(() => [
  "piece",
  ...(form.has_package_presentation ? ["package"] : []),
  ...(hasBoxPresentation.value ? ["box"] : []),
]);
const presentationLabel = (value) => value === "box" ? "Caja" : value === "package" ? "Paquete" : isKilogramUnit.value ? "Kilogramo" : "Pieza";
const selectedBranchIds = computed(() =>
  new Set(form.branch_ids.map((branchId) => Number(branchId)))
);
const categoriesForDepartment = computed(() => {
  if (!form.product_department_id) return [];

  return props.categoriesDB.filter((category) => {
    return Number(category.product_department_id) === Number(form.product_department_id);
  });
});
const marginBelowMinimum = computed(() => {
  const presentations = enabledPresentations.value;
  return presentations.some((presentation) => {
    const margin = actualMargin(presentation);
    return margin !== null && Math.round(margin * 100) / 100 < 10;
  });
});

const modalConfig = computed(() =>
  getProductModalConfig({
    mode: props.mode,
    totalErrors: Object.keys(form.errors || {}).length,
    processing: form.processing,
  })
);

function goToStep(step) {
  activeStep.value = Math.min(2, Math.max(1, Number(step) || 1));
}

function goToFirstInvalidStep(errors) {
  const fields = Object.keys(errors || {});
  if (fields.length > 0 && fields.every((field) => field === "branch_ids")) {
    activeStep.value = 2;
    return;
  }

  activeStep.value = 1;
}

const activeGalleryImage = computed(() => galleryImages.value[activeGalleryIndex.value] ?? null);
const activeGalleryImageSource = computed(() => activeGalleryImage.value?.source ?? null);
const canAddMoreImages = computed(() => galleryImages.value.length < MAX_PRODUCT_IMAGES);

function revokeGalleryPreviews() {
  galleryImages.value.forEach((image) => {
    if (image.temporary && image.source) URL.revokeObjectURL(image.source);
  });
}

function synchronizePrimaryImage() {
  const primaryImage = galleryImages.value[0] ?? null;
  form.image = primaryImage?.file ?? primaryImage?.source ?? null;

  if (activeGalleryIndex.value >= galleryImages.value.length) {
    activeGalleryIndex.value = Math.max(0, galleryImages.value.length - 1);
  }
}

function initializeImageGallery(product = null) {
  revokeGalleryPreviews();
  const existingImages = Array.isArray(product?.images) && product.images.length
    ? product.images
    : product?.image
      ? [{ url: product.image }]
      : [];

  galleryImages.value = existingImages
    .map((image, index) => {
      const source = image?.url ?? image?.image ?? image?.path ?? image;
      if (!source || typeof source !== "string") return null;

      return {
        id: image?.id ? `stored-${image.id}` : `stored-legacy-${index}`,
        databaseId: image?.id ? Number(image.id) : null,
        source,
        file: null,
        temporary: false,
        label: `Imagen ${index + 1}`,
      };
    })
    .filter(Boolean)
    .slice(0, MAX_PRODUCT_IMAGES);
  originalGallery.value = JSON.stringify(galleryImages.value.map((image) => image.id));
  activeGalleryIndex.value = 0;
  isEditingGalleryOrder.value = false;
}

function revokeFilePreview() {
  if (!filePreviewUrl.value) return;

  URL.revokeObjectURL(filePreviewUrl.value);
  filePreviewUrl.value = null;
}

function addImageFiles(files) {
  const selectedFiles = Array.from(files ?? []);
  if (!selectedFiles.length) return;

  const invalidFile = selectedFiles.find((file) => !ACCEPTED_IMAGE_TYPES.includes(file.type));
  if (invalidFile) {
    ErrorAlert({
      title: "Archivo no válido",
      message: "Solo se permiten imágenes JPG, PNG o WEBP.",
    });
    return;
  }

  const tooLargeFile = selectedFiles.find((file) => file.size > 2 * 1024 * 1024);
  if (tooLargeFile) {
    ErrorAlert({
      title: "Imagen demasiado grande",
      message: "Cada imagen debe pesar máximo 2 MB.",
    });
    return;
  }

  const availableSlots = MAX_PRODUCT_IMAGES - galleryImages.value.length;
  const acceptedFiles = selectedFiles.slice(0, Math.max(0, availableSlots));

  if (!acceptedFiles.length) {
    ErrorAlert({
      title: "Límite de imágenes alcanzado",
      message: "Cada producto puede tener máximo 8 imágenes.",
    });
    return;
  }

  galleryImages.value.push(...acceptedFiles.map((file, index) => ({
    id: `new-${Date.now()}-${index}-${file.name}`,
    databaseId: null,
    source: URL.createObjectURL(file),
    file,
    temporary: true,
    label: file.name,
  })));
  activeGalleryIndex.value = galleryImages.value.length - acceptedFiles.length;
  synchronizePrimaryImage();
  form.clearErrors("image");

  if (selectedFiles.length > acceptedFiles.length) {
    ErrorAlert({
      title: "Se agregaron las imágenes disponibles",
      message: "Solo se pueden conservar 8 imágenes por producto.",
    });
  }
}

function openFilePicker() {
  if (props.mode === "view") return;
  fileInput.value?.click();
}

function handleFileChange(event) {
  addImageFiles(event.target.files);
  event.target.value = "";
}

function handleDragOver() {
  if (props.mode === "view") return;
  isDragActive.value = true;
}

function handleDragLeave() {
  isDragActive.value = false;
}

function handleDrop(event) {
  if (props.mode === "view") return;
  isDragActive.value = false;
  addImageFiles(event.dataTransfer?.files);
}

function selectGalleryImage(index) {
  activeGalleryIndex.value = index;
}

function showPreviousImage() {
  if (galleryImages.value.length < 2) return;
  activeGalleryIndex.value = (activeGalleryIndex.value - 1 + galleryImages.value.length) % galleryImages.value.length;
}

function showNextImage() {
  if (galleryImages.value.length < 2) return;
  activeGalleryIndex.value = (activeGalleryIndex.value + 1) % galleryImages.value.length;
}

function removeGalleryImage(index = activeGalleryIndex.value) {
  if (props.mode === "view" || !galleryImages.value[index]) return;

  const [removedImage] = galleryImages.value.splice(index, 1);
  if (removedImage?.temporary) URL.revokeObjectURL(removedImage.source);
  synchronizePrimaryImage();
}

function moveGalleryImage(fromIndex, toIndex) {
  if (!isEditingGalleryOrder.value || fromIndex === toIndex || !galleryImages.value[fromIndex]) return;
  const boundedTarget = Math.min(Math.max(toIndex, 0), galleryImages.value.length - 1);
  const [image] = galleryImages.value.splice(fromIndex, 1);
  galleryImages.value.splice(boundedTarget, 0, image);
  activeGalleryIndex.value = boundedTarget;
  synchronizePrimaryImage();
}

function startGalleryDrag(index) {
  if (!isEditingGalleryOrder.value) return;
  draggedGalleryIndex.value = index;
}

function dropGalleryImage(index) {
  if (draggedGalleryIndex.value === null) return;
  moveGalleryImage(draggedGalleryIndex.value, index);
  draggedGalleryIndex.value = null;
}

function saveGalleryOrder() {
  isEditingGalleryOrder.value = false;
  synchronizePrimaryImage();
}

function galleryPayload(data) {
  const galleryChanged = JSON.stringify(galleryImages.value.map((image) => image.id)) !== originalGallery.value;
  if (props.mode === 'edit' && !galleryChanged) {
    return { ...data, image: null };
  }
  const images = {};
  const imageOrder = [];

  galleryImages.value.forEach((image) => {
    if (image.file) {
      images[image.id] = image.file;
      imageOrder.push(`new:${image.id}`);
      return;
    }

    if (image.databaseId) imageOrder.push(`stored:${image.databaseId}`);
  });

  return {
    ...data,
    // La galería sustituye al campo histórico; el servidor conservará esta
    // primera posición como imagen principal para los módulos antiguos.
    image: null,
    images,
    image_order: imageOrder,
    has_gallery_images: true,
  };
}

function addBarcode() {
  form.barcodes.push("");
}
function isCurrentBranch(branchId) {
  return Number(branchId) === Number(props.branch?.id);
}

function removeBarcode(index) {
  if (form.barcodes.length === 1) return;
  form.barcodes.splice(index, 1);
}

function setCreateDefaults() {
  revokeFilePreview();
  revokeGalleryPreviews();
  if (fileInput.value) {
    fileInput.value.value = "";
  }

  form.barcodes = [""];
  form.branch_ids = [];
  ensureCurrentBranchSelected();
  form.inventory_unit = "pza";
  form.has_box_presentation = false;
  form.has_package_presentation = false;
  form.pieces_per_box = "";
  form.pieces_per_package = "";
  form.packages_per_box = "";
  form.name = "";
  form.search_aliases = [""];
  form.min_stock = 0;
  form.product_department_id = "";
  form.category_id = "";
  form.category_name = "";
  form.cost_per_piece = "";
  form.sale_price_per_piece = "";
  form.cost_per_box = "";
  form.sale_price_per_box = "";
  form.cost_per_package = "";
  form.sale_price_per_package = "";
  form.allow_low_margin = false;
  form.entry_date = localDateInput();
  form.active = true;
  form.image = null;
  galleryImages.value = [];
  activeGalleryIndex.value = 0;
  isEditingGalleryOrder.value = false;
  form.quantity = null;
  form.kilos = null;
  form.liters = null;
  form.record_version = "";
  form.catalog_version = null;
  initializePricingFields();
}

function ensureCurrentBranchSelected() {
  const currentBranchId = props.branch?.id;

  if (!currentBranchId) return;

  const exists = form.branch_ids.some(
    (branchId) => Number(branchId) === Number(currentBranchId)
  );

  if (!exists) {
    form.branch_ids.push(currentBranchId);
  }
}

function toggleBranchSelection(branchId) {
  if (props.mode === "view" || isCurrentBranch(branchId)) return;

  if (selectedBranchIds.value.has(Number(branchId))) {
    form.branch_ids = form.branch_ids.filter((id) => Number(id) !== Number(branchId));
    return;
  }

  form.branch_ids = [...form.branch_ids, branchId];
}

function isBranchSelected(branchId) {
  return selectedBranchIds.value.has(Number(branchId));
}

watch(
  () => [props.mode, props.branch?.id],
  ([mode]) => {
    if (mode !== "create") return;
    setCreateDefaults();
  },
  { immediate: true }
);

for (const presentation of ["piece", "box"]) {
  watch(
    () => [form[`cost_per_${presentation}`], form[`${presentation}_margin_percentage`], form[`${presentation}_pricing_mode`]],
    () => syncPresentationPrice(presentation)
  );
}

watch(
  () => form.product_department_id,
  () => {
    const selectedCategoryBelongsToDepartment = categoriesForDepartment.value.some((category) => {
      return Number(category.id) === Number(form.category_id);
    });

    if (!selectedCategoryBelongsToDepartment) {
      form.category_id = "";
    }
  }
);

watch(
  () => form.category_id,
  (categoryId) => {
    if (!categoryId) return;

    const category = props.categoriesDB.find((item) => Number(item.id) === Number(categoryId));

    if (category?.product_department_id) {
      form.product_department_id = category.product_department_id;
    }
  }
);

watch(
  () => form.inventory_unit,
  (unit) => {
    if (unit === "kg") {
      form.has_box_presentation = false;
      form.has_package_presentation = false;
      form.pieces_per_box = "";
      form.pieces_per_package = "";
      form.packages_per_box = "";
      form.cost_per_box = "";
      form.sale_price_per_box = "";
    }
  }
);

watch(
  () => form.image,
  (value) => {
    if (!(value instanceof File)) {
      revokeFilePreview();
    }
  }
);

onBeforeUnmount(() => {
  revokeFilePreview();
  revokeGalleryPreviews();
});

function submit() {
  const branchSlug = props.branch?.slug;

  if (!branchSlug) {
    console.error("No llegó branch.slug al modal:", props.branch);
    return;
  }

  if (marginBelowMinimum.value && !form.allow_low_margin) {
    ErrorAlert({
      title: "Porcentaje de ganancia menor al permitido",
      message: "El porcentaje mínimo es 10%. Usa el botón de autorización para continuar con un porcentaje menor.",
    });

    return;
  }
  ensureCurrentBranchSelected();
  pendingFormSnapshot.value = captureFormSnapshot();

  if (props.mode === "create") {
    form.transform((data) => galleryPayload(data)).post(
      route("inventory.branches.products.store", {
        branch: branchSlug,
      }),
      {
        forceFormData: true,
        preserveState: true,
        preserveScroll: true,
        onSuccess: () => {
          pendingFormSnapshot.value = null;

          ToastAlert({
            title: "Producto creado correctamente",
          });

          form.clearErrors();
          activeStep.value = 1;
          setCreateDefaults();
          emit("close");
        },
        onError: (errors) => {
          restoreFormSnapshot(pendingFormSnapshot.value);
          pendingFormSnapshot.value = null;
          goToFirstInvalidStep(errors);

          const barcodeError = form.errors["barcodes.0"];

          if (barcodeError) {
            ErrorAlert({
              title: "Código ya registrado",
              message: `
        <div style="text-align:left;line-height:1.7;">
            ${barcodeError}
        </div>
    `,
            });

            form.clearErrors("barcodes.0");
            form.clearErrors("barcodes");
            return;
          }

          ErrorAlert({
            title: "Error al crear producto",
            message:
              errors.name ||
              errors.search_aliases ||
              errors.product_department_id ||
              errors.category_id ||
              errors.category_name ||
              errors.inventory_unit ||
              errors.cost_per_piece ||
              errors.cost_per_box ||
              errors.sale_price_per_piece ||
              errors.sale_price_per_box ||
              errors.branch_ids ||
              errors.product ||
              "Revisa los datos capturados",
          });
        },
      }
    );

    return;
  }

  if (props.mode === "edit") {
    form
      .transform((data) => ({
        ...galleryPayload(data),
        _method: "PUT",
      }))
      .post(
        route("inventory.branches.products.update", {
          branch: props.product.branch_slug ?? branchSlug,
          product: props.product.id,
        }),
        {
          forceFormData: true,
          preserveState: true,
          preserveScroll: true,
          onSuccess: () => {
            pendingFormSnapshot.value = null;

            ToastAlert({
              title: "Producto actualizado correctamente",
            });

            emit("close");
          },
          onError: (errors) => {
            restoreFormSnapshot(pendingFormSnapshot.value);
            pendingFormSnapshot.value = null;
            goToFirstInvalidStep(errors);

            const barcodeError =
              errors["barcodes.0"] ||
              errors.barcodes ||
              form.errors["barcodes.0"];

            if (barcodeError) {
              ErrorAlert({
                title: "Código ya registrado",
                message: barcodeError,
              }).then(() => {
                form.clearErrors("barcodes.0");
                form.clearErrors("barcodes");
              });

              return;
            }

            ErrorAlert({
              title: "No se pudo actualizar el producto",
              message:
                errors.product ||
                errors.catalog_version ||
                errors.record_version ||
                errors.name ||
                errors.search_aliases ||
                errors.product_department_id ||
                errors.category_id ||
                errors.category_name ||
                errors.inventory_unit ||
                errors.cost_per_piece ||
                errors.cost_per_box ||
                errors.sale_price_per_piece ||
                errors.sale_price_per_box ||
                errors.branch_ids ||
                "Revisa los datos capturados",
            });
          },
        }
      );
  }
}
</script>

<template>
  <GlobalModal
    v-bind="modalConfig"
    :sections="modalSections"
    :active-section="activeStep"
    :show-footer="false"
    @select-section="goToStep"
    @save="submit"
    @close="$emit('close')"
  >
    <div class="bg-background p-4 md:p-5 xl:p-6">
      <input
        ref="fileInput"
        type="file"
        accept="image/*"
        multiple
        class="hidden"
        @change="handleFileChange"
      />

      <div
        v-show="activeStep === 1"
        class="grid grid-cols-1 gap-5 xl:grid-cols-[260px_minmax(0,1fr)]"
      >
        <section class="min-w-0 space-y-3 xl:sticky xl:top-4 xl:self-start">
          <div
            class="relative aspect-[5/4] overflow-hidden rounded-[22px] border bg-secondary transition md:aspect-square xl:aspect-[4/5]"
            :class="isDragActive ? 'border-primary bg-background ring-2 ring-primary/20' : 'border-secondary'"
            @dragover.prevent="handleDragOver"
            @dragleave.prevent="handleDragLeave"
            @drop.prevent="handleDrop"
          >
            <img
              v-if="activeGalleryImageSource"
              :src="activeGalleryImageSource"
              :alt="`${form.name || 'Producto'} — imagen ${activeGalleryIndex + 1}`"
              class="h-full w-full bg-background object-contain"
            />
            <button
              v-else
              type="button"
              class="flex h-full w-full flex-col items-center justify-center px-5 text-center"
              :disabled="mode === 'view'"
              @click="openFilePicker"
            >
              <span class="material-symbols-outlined text-[42px] text-text opacity-30">image</span>
              <p class="mt-3 text-sm font-semibold text-text">
                {{ mode === "view" ? "Sin imágenes" : "Selecciona o arrastra imágenes" }}
              </p>
              <p v-if="mode !== 'view'" class="mt-1 text-xs text-text opacity-70">JPG, PNG o WEBP · máximo 2 MB</p>
            </button>

            <template v-if="galleryImages.length > 1">
              <button
                type="button"
                class="absolute left-2 top-1/2 inline-flex h-10 w-10 -translate-y-1/2 items-center justify-center rounded-full bg-background/90 text-text shadow-sm transition hover:bg-background focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                aria-label="Ver imagen anterior"
                @click="showPreviousImage"
              >
                <span class="material-symbols-outlined">chevron_left</span>
              </button>
              <button
                type="button"
                class="absolute right-2 top-1/2 inline-flex h-10 w-10 -translate-y-1/2 items-center justify-center rounded-full bg-background/90 text-text shadow-sm transition hover:bg-background focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
                aria-label="Ver imagen siguiente"
                @click="showNextImage"
              >
                <span class="material-symbols-outlined">chevron_right</span>
              </button>
              <p class="absolute bottom-2 left-1/2 -translate-x-1/2 rounded-full bg-background/90 px-2.5 py-1 text-xs font-semibold text-text shadow-sm">
                {{ activeGalleryIndex + 1 }} de {{ galleryImages.length }}
              </p>
            </template>
          </div>

          <div v-if="galleryImages.length" class="flex gap-2 overflow-x-auto pb-1" aria-label="Miniaturas de imágenes">
            <button
              v-for="(image, index) in galleryImages"
              :key="image.id"
              type="button"
              class="h-14 w-14 shrink-0 overflow-hidden rounded-xl border-2 bg-secondary transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary"
              :class="index === activeGalleryIndex ? 'border-primary' : 'border-transparent hover:border-secondary'"
              :aria-label="`Ver imagen ${index + 1}`"
              @click="selectGalleryImage(index)"
            >
              <img :src="image.source" :alt="image.label" class="h-full w-full object-cover" />
            </button>
          </div>

          <div v-if="mode !== 'view'" class="grid gap-2 sm:grid-cols-2 xl:grid-cols-1">
            <button
              v-if="canAddMoreImages"
              type="button"
              class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-secondary bg-background px-3 py-2.5 text-sm font-semibold text-text transition hover:border-primary hover:text-primary"
              @click="openFilePicker"
            >
              <span class="material-symbols-outlined text-[20px]">add_photo_alternate</span>
              Agregar imágenes
            </button>
            <button
              v-if="galleryImages.length"
              type="button"
              class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-secondary bg-background px-3 py-2.5 text-sm font-semibold text-text transition hover:border-primary hover:text-primary"
              @click="removeGalleryImage()"
            >
              <span class="material-symbols-outlined text-[20px]">delete</span>
              Quitar imagen
            </button>
            <button
              v-if="mode === 'edit' && galleryImages.length > 1"
              type="button"
              class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl border border-secondary bg-background px-3 py-2.5 text-sm font-semibold text-text transition hover:border-primary hover:text-primary"
              :class="isEditingGalleryOrder ? 'border-primary text-primary' : ''"
              @click="isEditingGalleryOrder = !isEditingGalleryOrder"
            >
              <span class="material-symbols-outlined text-[20px]">reorder</span>
              Editar orden
            </button>
            <button
              v-if="mode === 'edit' && isEditingGalleryOrder"
              type="button"
              class="inline-flex min-h-11 items-center justify-center gap-2 rounded-xl bg-primary px-3 py-2.5 text-sm font-semibold text-white transition hover:brightness-95"
              @click="saveGalleryOrder"
            >
              <span class="material-symbols-outlined text-[20px]">save</span>
              Guardar cambios
            </button>
          </div>

          <p v-if="mode !== 'view'" class="text-center text-xs text-text opacity-65">
            {{ galleryImages.length }} de {{ MAX_PRODUCT_IMAGES }} imágenes
          </p>

          <div v-if="isEditingGalleryOrder" class="rounded-2xl border border-secondary bg-secondary p-3">
            <p class="mb-2 text-xs font-semibold text-text">Arrastra o usa las flechas para definir el orden.</p>
            <div class="space-y-2">
              <div
                v-for="(image, index) in galleryImages"
                :key="`order-${image.id}`"
                class="flex items-center gap-2 rounded-xl bg-background p-2"
                :class="draggedGalleryIndex === index ? 'ring-2 ring-primary/30' : ''"
                draggable="true"
                @dragstart="startGalleryDrag(index)"
                @dragover.prevent
                @drop.prevent="dropGalleryImage(index)"
              >
                <span class="material-symbols-outlined cursor-grab text-text opacity-55">drag_indicator</span>
                <img :src="image.source" :alt="image.label" class="h-10 w-10 rounded-lg object-cover" />
                <span class="min-w-0 flex-1 truncate text-xs font-semibold text-text">{{ index + 1 }}. {{ image.label }}</span>
                <div class="flex shrink-0 gap-1">
                  <button type="button" class="rounded-lg p-1 text-text hover:bg-secondary disabled:opacity-30" :disabled="index === 0" :aria-label="`Subir imagen ${index + 1}`" @click="moveGalleryImage(index, index - 1)">
                    <span class="material-symbols-outlined text-[18px]">arrow_upward</span>
                  </button>
                  <button type="button" class="rounded-lg p-1 text-text hover:bg-secondary disabled:opacity-30" :disabled="index === galleryImages.length - 1" :aria-label="`Bajar imagen ${index + 1}`" @click="moveGalleryImage(index, index + 1)">
                    <span class="material-symbols-outlined text-[18px]">arrow_downward</span>
                  </button>
                </div>
              </div>
            </div>
          </div>
        </section>

        <div class="min-w-0 space-y-4">
        <section class="space-y-3">
          <div class="border-y border-secondary py-4">
            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2">
              <div class="min-w-0">
                <div class="mb-3 flex min-h-9 items-center justify-end">
                  <button
                    v-if="mode !== 'view'"
                    type="button"
                    @click="addBarcode"
                    class="inline-flex items-center justify-center rounded-xl border border-secondary bg-background px-3 py-2 text-xs font-semibold text-text transition hover:border-primary hover:text-primary"
                  >
                    Agregar código
                  </button>
                </div>

                <div class="max-h-[152px] space-y-2 overflow-y-auto pr-1">
                  <div
                    v-for="(barcode, index) in form.barcodes"
                    :key="index"
                    class="flex items-start gap-2"
                  >
                    <div class="min-w-0 flex-1">
                      <InputField
                        :label="index === 0 ? 'Código principal' : `Alterno ${index}`"
                        :field="`barcodes.${index}`"
                        validation-field="barcode"
                        v-model="form.barcodes[index]"
                        icon="barcode_scanner"
                        select-on-enter
                        :data-modal-autofocus="index === 0 ? '' : null"
                        :error="barcodeFieldError(index)"
                        :readonly="mode === 'view'"
                        @validate="clearBarcodeError(index)"
                      />
                    </div>

                    <ActionIconButton
                      v-if="form.barcodes.length > 1 && mode !== 'view'"
                      class="mt-7 shrink-0"
                      icon="delete"
                      title="Eliminar código"
                      variant="red"
                      @click="removeBarcode(index)"
                    />
                  </div>
                </div>
              </div>

              <div class="min-w-0 border-t border-secondary pt-4 lg:border-l lg:border-t-0 lg:pl-4 lg:pt-0">
                <div class="mb-3 flex min-h-9 items-center justify-end">
                  <button
                    v-if="mode !== 'view'"
                    type="button"
                    @click="addSearchAlias"
                    class="inline-flex items-center justify-center rounded-xl border border-secondary bg-background px-3 py-2 text-xs font-semibold text-text transition hover:border-primary hover:text-primary"
                  >
                    Agregar alias
                  </button>
                </div>

                <div class="max-h-[152px] space-y-2 overflow-y-auto pr-1">
                  <div
                    v-for="(alias, index) in form.search_aliases"
                    :key="index"
                    class="flex items-start gap-2"
                  >
                    <div class="min-w-0 flex-1">
                      <InputField
                        :label="index === 0 ? 'Alias de búsqueda' : `Alias ${index + 1}`"
                        :field="`search_aliases.${index}`"
                        validation-field="search_alias"
                        v-model="form.search_aliases[index]"
                        icon="manage_search"
                        preserve-case
                        placeholder="Ej. skw"
                        :error="searchAliasFieldError(index)"
                        :readonly="mode === 'view'"
                        @validate="clearSearchAliasError(index)"
                      />
                    </div>

                    <ActionIconButton
                      v-if="form.search_aliases.length > 1 && mode !== 'view'"
                      class="mt-7 shrink-0"
                      icon="delete"
                      title="Eliminar alias"
                      variant="red"
                      @click="removeSearchAlias(index)"
                    />
                  </div>
                </div>
              </div>
            </div>
          </div>
        </section>

        <section class="space-y-4">

          <div class="grid grid-cols-1 gap-3 md:grid-cols-2 2xl:grid-cols-3">
            <InputField
              label="Nombre"
              field="name"
              validation-field="product_name"
              v-model="form.name"
              preserve-case
              :error="form.errors.name"
              :readonly="mode === 'view'"
              class="md:col-span-2 2xl:col-span-3"
              @validate="clearFieldErrors('name')"
            />

            <SelectField
              label="Departamento"
              field="product_department_id"
              v-model="form.product_department_id"
              :options="productDepartmentsDB"
              placeholder="Selecciona un departamento"
              :disabled="mode === 'view'"
              :error="form.errors.product_department_id"
              @validate="clearFieldErrors('product_department_id')"
              @change="clearFieldErrors('product_department_id')"
            />

            <SelectField
              label="Categoría"
              field="category_id"
              v-model="form.category_id"
              :options="categoriesForDepartment"
              placeholder="Selecciona una categoría"
              :disabled="mode === 'view' || !form.product_department_id"
              :error="form.errors.category_id || form.errors.category_name"
              @validate="clearFieldErrors('category_id', 'category_name')"
              @change="clearFieldErrors('category_id', 'category_name')"
            />

            <SelectField
              label="Unidad base de inventario"
              field="inventory_unit"
              v-model="form.inventory_unit"
              :options="units"
              placeholder="Selecciona unidad base"
              :disabled="mode === 'view'"
              @validate="clearFieldErrors('inventory_unit')"
              @change="clearFieldErrors('inventory_unit')"
            />

            <div
              v-if="!isKilogramUnit"
              class="relative"
            >
              <label class="mb-1 block text-sm font-semibold text-text">
                Captura y vende por
              </label>
              <div class="grid h-[46px] grid-cols-2 items-center divide-x divide-secondary rounded-xl border border-secondary bg-background">
                <div class="flex items-center justify-between gap-2 px-3 text-sm">
                  <span>Paquete</span>
                  <ToggleSwitch v-model="form.has_package_presentation" :disabled="mode === 'view'" role="switch" :aria-checked="form.has_package_presentation" aria-label="Captura y venta por paquete" class="shrink-0" />
                </div>
                <div class="flex items-center justify-between gap-2 px-3 text-sm">
                  <span>Caja</span>
                  <ToggleSwitch v-model="form.has_box_presentation" :disabled="mode === 'view'" role="switch" :aria-checked="form.has_box_presentation" aria-label="Captura y venta por caja" class="shrink-0" />
                </div>
              </div>
            </div>

            <InputField
              v-if="hasBoxPresentation && !form.has_package_presentation"
              label="Piezas por caja"
              field="pieces_per_box"
              validation-field="quantity"
              v-model="form.pieces_per_box"
              :error="form.errors.pieces_per_box"
              type="text"
              inputmode="numeric"
              placeholder="Ej. 12"
              :readonly="mode === 'view'"
              @validate="clearFieldErrors('pieces_per_box')"
            />


            <InputField
              v-if="form.has_package_presentation"
              label="Piezas por paquete"
              field="pieces_per_package"
              v-model="form.pieces_per_package"
              :error="form.errors.pieces_per_package"
              type="text"
              inputmode="numeric"
              placeholder="Ej. 50"
              :readonly="mode === 'view'"
              @validate="clearFieldErrors('pieces_per_package')"
            />

            <InputField
              v-if="form.has_box_presentation && form.has_package_presentation"
              label="Paquetes por caja"
              field="packages_per_box"
              v-model="form.packages_per_box"
              :error="form.errors.packages_per_box"
              type="text"
              inputmode="numeric"
              placeholder="Ej. 12"
              :readonly="mode === 'view'"
              @validate="clearFieldErrors('packages_per_box')"
            />

            <InputField
              :label="`Stock mínimo (${minimumStockPresentationLabel})`"
              field="min_stock"
              :validation-field="isKilogramUnit ? 'kilogram_quantity' : 'product_piece_quantity'"
              v-model="form.min_stock"
              :error="form.errors.min_stock"
              type="text"
              inputmode="decimal"
              :readonly="mode === 'view'"
              @validate="clearFieldErrors('min_stock')"
            />
            <InputField
              v-if="!canManagePricing"
              :label="isKilogramUnit ? 'Precio compra por kilogramo' : 'Precio compra por pieza'"
              field="cost_per_piece"
              validation-field="product_price"
              v-model="form.cost_per_piece"
              prefix="$"
              :error="form.errors.cost_per_piece"
              type="text"
              step="0.01"
              :readonly="mode === 'view'"
              @validate="clearFieldErrors('cost_per_piece')"
            />

            <InputField
              v-if="hasBoxPresentation && !canManagePricing"
              label="Precio compra por caja"
              field="cost_per_box"
              validation-field="product_price"
              v-model="form.cost_per_box"
              prefix="$"
              :error="form.errors.cost_per_box"
              type="text"
              step="0.01"
              :readonly="mode === 'view'"
              @validate="clearFieldErrors('cost_per_box')"
            />

            <template v-if="canManagePricing">
              <section
                v-for="presentation in enabledPresentations"
                :key="presentation"
                :aria-label="`Precios por ${presentationLabel(presentation).toLowerCase()}`"
                class="grid gap-x-3 gap-y-2 border-t border-secondary pt-3 md:col-span-2 2xl:col-span-3 md:grid-cols-3"
              >
                <h3 class="text-sm font-semibold text-text md:col-span-3">{{ presentationLabel(presentation) }}</h3>
                <InputField
                  label="Precio de compra"
                  :field="`cost_per_${presentation}`"
                  validation-field="product_price"
                  v-model="form[`cost_per_${presentation}`]"
                  prefix="$"
                  :error="form.errors[`cost_per_${presentation}`]"
                  type="text"
                  step="0.01"
                  :readonly="mode === 'view'"
                  @validate="clearFieldErrors(`cost_per_${presentation}`)"
                />
                <div>
                  <InputField
                    label="Ganancia sobre el costo"
                    validation-field="margin_percentage"
                    :field="`${presentation}_margin_percentage`"
                    :model-value="displayedMargin(presentation)"
                    @update:modelValue="handlePresentationMargin(presentation, $event)"
                    suffix="%"
                    type="text"
                    inputmode="decimal"
                    :error="form.errors[`${presentation}_margin_percentage`]"
                    :readonly="presentation === 'package' || mode === 'view' || !(Number(form[`cost_per_${presentation}`]) > 0)"
                    @validate="clearFieldErrors(`${presentation}_margin_percentage`)"
                  />
                  <p v-if="Number(form[`cost_per_${presentation}`]) <= 0" class="mt-1 text-xs text-text opacity-70">
                    Con costo cero, el porcentaje no aplica. Captura el precio de venta.
                  </p>
                </div>
                <InputField
                  label="Precio de venta"
                  :field="`sale_price_per_${presentation}`"
                  validation-field="product_price"
                  :model-value="form[`sale_price_per_${presentation}`]"
                  @update:modelValue="handlePresentationSalePrice(presentation, $event)"
                  prefix="$"
                  :error="form.errors[`sale_price_per_${presentation}`]"
                  type="text"
                  step="0.01"
                  :readonly="mode === 'view'"
                  @validate="clearFieldErrors(`sale_price_per_${presentation}`)"
                />
              </section>

              <div
                v-if="marginBelowMinimum && mode !== 'view'"
                class="rounded-xl border border-primary bg-secondary p-3 md:col-span-2 2xl:col-span-3"
              >
                <p class="text-sm font-semibold text-primary">
                  El porcentaje de ganancia es menor al 10%.
                </p>
                <p class="mt-1 text-xs text-text opacity-75">
                  Esta excepción debe autorizarse antes de guardar el producto.
                </p>
                <button
                  type="button"
                  class="mt-3 rounded-lg border px-3 py-2 text-xs font-semibold transition"
                  :class="form.allow_low_margin
                    ? 'border-accent bg-accent text-white'
                    : 'border-primary bg-background text-primary hover:bg-secondary'"
                  @click="form.allow_low_margin = !form.allow_low_margin"
                >
                  {{ form.allow_low_margin ? 'Excepción autorizada' : 'Autorizar porcentaje menor al 10%' }}
                </button>
              </div>
            </template>
            <InputField
              v-if="form.has_package_presentation && !canManagePricing"
              label="Precio compra por paquete"
              field="cost_per_package"
              v-model="form.cost_per_package"
              :error="form.errors.cost_per_package"
              type="text"
              inputmode="decimal"
              :readonly="mode === 'view'"
              @validate="clearFieldErrors('cost_per_package')"
            />
          </div>
        </section>
        </div>

      </div>

      <section v-show="activeStep === 2" class="space-y-5">
          <div class="flex justify-end">
            <button
              v-if="mode !== 'view'"
              type="button"
              class="inline-flex items-center justify-center rounded-xl border border-secondary bg-background px-4 py-2 text-sm font-semibold text-text transition hover:border-primary hover:text-primary"
              @click="
                form.branch_ids.length === branchesDB.length
                  ? (form.branch_ids = [props.branch?.id].filter(Boolean))
                  : (form.branch_ids = branchesDB.map((branch) => branch.id))
              "
            >
              {{
                form.branch_ids.length === branchesDB.length
                  ? 'Quitar todas'
                  : 'Seleccionar todas'
              }}
            </button>
          </div>

          <div class="overflow-y-auto py-4 xl:max-h-[320px]">
            <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 xl:grid-cols-3">
              <SelectionCheckboxCard
                v-for="branchItem in branchesDB"
                :key="branchItem.id"
                variant="solid"
                icon="storefront"
                class="min-h-[116px]"
                :checked="isBranchSelected(branchItem.id)"
                :disabled="mode === 'view' || isCurrentBranch(branchItem.id)"
                :highlighted="isCurrentBranch(branchItem.id)"
                :title="branchItem.name"
                :description="
                  isCurrentBranch(branchItem.id)
                    ? 'Sucursal actual'
                    : isBranchSelected(branchItem.id)
                      ? 'Haz clic para eliminar'
                      : 'Haz clic para agregar'
                "
                :badge="isCurrentBranch(branchItem.id) ? 'Fija' : ''"
                @toggle="toggleBranchSelection(branchItem.id)"
              />
            </div>
          </div>

          <p v-if="form.errors.branch_ids" class="text-xs text-primary">
            {{ form.errors.branch_ids }}
          </p>
      </section>
    </div>

    <template #footer>
      <div class="flex items-center justify-between gap-3 border-t border-secondary bg-background px-5 py-4 md:px-8">
        <button
          v-if="activeStep > 1"
          type="button"
          class="rounded-xl border border-secondary bg-background px-4 py-2.5 text-sm font-semibold text-text transition hover:border-primary hover:text-primary"
          @click="goToStep(activeStep - 1)"
        >
          Volver a datos
        </button>
        <span v-else />

        <div class="flex items-center gap-3">
          <button
            type="button"
            class="rounded-xl border border-secondary bg-background px-4 py-2.5 text-sm font-semibold text-text transition hover:border-primary hover:text-primary"
            @click="$emit('close')"
          >
            Cancelar
          </button>
          <button
            v-if="activeStep < 2"
            type="button"
            class="rounded-xl bg-primary px-5 py-2.5 text-sm font-semibold text-white transition hover:brightness-95"
            @click="goToStep(activeStep + 1)"
          >
            Continuar
          </button>
          <button
            v-else-if="mode !== 'view'"
            type="button"
            class="rounded-xl bg-primary px-5 py-2.5 text-sm font-semibold text-white transition hover:brightness-95 disabled:cursor-not-allowed disabled:opacity-60"
            data-modal-autofocus
            :disabled="form.processing"
            @click="submit"
          >
            {{ form.processing ? 'Guardando...' : mode === 'edit' ? 'Actualizar producto' : 'Guardar producto' }}
          </button>
        </div>
      </div>
    </template>
  </GlobalModal>
</template>
