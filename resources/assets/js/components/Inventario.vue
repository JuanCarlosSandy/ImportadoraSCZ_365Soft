<template>
  <main class="main">
    <Toast :breakpoints="{ '920px': { width: '100%', right: '0', left: '0' } }" style="padding-top: 10px;"
      appendTo="body" :baseZIndex="99999"></Toast>
    <div class="loading-overlay" v-if="isLoading">
      <div class="loading-container">
        <div class="spinner"></div>
        <div class="loading-text">LOADING...</div>
      </div>
    </div>
    <Panel>
      <template #header>
        <div class="panel-header">
          <div class="panel-title-section">
            <i class="pi pi-bars"></i>
            <h4 class="panel-title">INVENTARIO</h4>
          </div>
        </div>
      </template>

      <div class="info-tip">
        <i class="pi pi-info-circle"></i>
        <span>
          Filtre por almacén para poder ver los datos. Importar datos desde un Excel, Exportar un reporte en Excel o PDF
          del
          inventario seleccionado.
        </span>
      </div>

<div class="filters-container">
  <div class="filter-row">

    <!-- Almacén -->
    <div class="filter-group-almacen">
      <label class="filter-label">
        ALMACÉN DE TRABAJO
      </label>

      <Dropdown
        v-model="AlmacenSeleccionado"
        :options="arrayAlmacenes"
        optionLabel="nombre_almacen"
        optionValue="id"
        placeholder="Seleccione un almacén"
        @change="getDatosAlmacen"
        class="dropdown-full"
      />
    </div>

    <!-- Ordenar inventario -->
    <div class="filter-group-almacen">
      <label class="filter-label">
        ORDENAR PRODUCTOS
      </label>

      <Dropdown
        v-model="ordenInventario"
        :options="opcionesOrden"
        optionLabel="label"
        optionValue="value"
        placeholder="Ordenar por"
        @change="cambiarOrdenInventario"
        class="dropdown-full"
      />
    </div>

    <!-- Acciones -->
    <div class="filter-group-actions">
      <label class="filter-label">ACCIONES</label>

      <div class="panel-actions">
       <Button
  label="Exportar"
  icon="pi pi-download"
  @click="exportarInventario"
  class="p-button-info p-button-sm btn-sm-input"
/>
<Button :label="mostrarLabel ? 'Importar' : ''" icon="pi pi-upload" @click="abrirModalImportar()"
                class="p-button-success p-button-sm btn-sm-input" />
      </div>
    </div>

  </div>
</div>

      <div class="toolbar-container">
        <div class="search-bar">
          <span class="p-input-icon-left">
            <i class="pi pi-search" />
            <InputText v-model="buscar" placeholder="Texto a buscar" class="input-full" @keyup="buscarInventario" />
          </span>
        </div>
        <div class="toolbar">
          <Button :label="mostrarLabel ? 'Limpiar' : ''" icon="pi pi-refresh" @click="resetBusqueda"
            class="p-button-warning p-button-sm btn-sm-input" />
        </div>
      </div>
      <!-- DataTable para vista por Item -->

      <DataTable v-if="tipoSeleccionado == 'item'" :value="arrayInventario"
        class="p-datatable-sm p-datatable-gridlines tabla-pro" responsiveLayout="scroll">

        <Column field="codigo" header="Código"></Column>

        <Column field="nombre_producto" header="Producto"></Column>

        <!-- Stock del almacén seleccionado -->
        <Column header="Stock Actual">
          <template #body="slotProps">

            <span v-if="slotProps.data.saldo_stock_total == 0" style="color: #dc2626; font-weight: bold;">
              <i class="pi pi-exclamation-triangle" style="margin-right: 5px;"></i>
              Sin Stock
            </span>

            <span v-else>
              {{ slotProps.data.saldo_stock_total }}
              {{ slotProps.data.descripcion_fabrica }}
            </span>

          </template>
        </Column>

        <!-- Stock del depósito: ocultar si el depósito es el seleccionado -->
        <Column v-if="Number(AlmacenSeleccionado) !== 2" header="Stock Depósito">
          <template #body="slotProps">

            <span v-if="Number(slotProps.data.stock_deposito || 0) === 0" style="color: #dc2626; font-weight: 600;">
              Sin Stock
            </span>

            <span v-else>
              {{ slotProps.data.stock_deposito }}
              {{ slotProps.data.descripcion_fabrica }}
            </span>

          </template>
        </Column>

        <!-- Columnas dinámicas de otros almacenes -->
        <Column v-for="almacen in arrayAlmacenesColumnas" :key="almacen.id" :header="almacen.nombre_almacen">
          <template #body="slotProps">

            <span v-if="Number(slotProps.data['stock_almacen_' + almacen.id] || 0) === 0"
              style="color: #dc2626; font-weight: 600;">
              Sin Stock
            </span>

            <span v-else>
              {{ slotProps.data['stock_almacen_' + almacen.id] }}
              {{ slotProps.data.descripcion_fabrica }}
            </span>

          </template>
        </Column>

      </DataTable>


      <!-- DataTable para vista por Lote -->
      <DataTable v-if="tipoSeleccionado == 'lote'" :value="arrayInventario" class="p-datatable-sm p-datatable-gridlines"
        responsiveLayout="scroll">
        <Column field="nombre_producto" header="ITEM"></Column>
        <Column field="nombre_proveedor" header="PROVEEDOR"></Column>
        <Column field="unidad_envase" header="UNID X PAQ"></Column>
        <Column field="stock_en_paquetes" header="STOCK CAJAS">
          <template #body="slotProps">
            <span v-if="slotProps.data.stock_en_paquetes == 0"
              style="color: #dc2626; font-weight: bold; display: flex; align-items: center;">
              <i class="pi pi-exclamation-triangle" style="margin-right: 6px; font-size: 1.1em;"></i>
              Sin Stock
            </span>
            <span v-else>
              {{ slotProps.data.stock_en_paquetes }}
            </span>
          </template>
        </Column>
        <Column field="saldo_stock" header="STOCK UNIDADES">
          <template #body="slotProps">
            <span v-if="slotProps.data.saldo_stock == 0"
              style="color: #dc2626; font-weight: bold; display: flex; align-items: center;">
              <i class="pi pi-exclamation-triangle" style="margin-right: 6px; font-size: 1.1em;"></i>
              Sin Stock
            </span>
            <span v-else>
              {{ slotProps.data.saldo_stock }}
            </span>
          </template>
        </Column>
        <Column field="fecha_ingreso" header="FECHA INGRESO"></Column>
      </DataTable>

      <!-- Paginación manual del servidor -->
      <Paginator :rows="pagination.per_page" :totalRecords="pagination.total"
        :first="(pagination.current_page - 1) * pagination.per_page" @page="onPageChange" />
    </Panel>
    <!-- Fin ejemplo de tabla Listado -->

    <!--Inicio del modal agregar/actualizar-->

    <!--Fin del modal-->

    <div v-if="modalImportar">
      <ImportarExcelInventario @cerrar="cerrarModalImportar" />
    </div>
  </main>
</template>

<script>
import Toast from "primevue/toast";
import ToastService from 'primevue/toastservice';
import Panel from "primevue/panel";
import Swal from "sweetalert2";
import Button from "primevue/button";
import Dropdown from "primevue/dropdown";
import InputText from "primevue/inputtext";
import DataTable from "primevue/datatable";
import Column from "primevue/column";
import RadioButton from "primevue/radiobutton";
import Paginator from "primevue/paginator";

export default {
  components: {
    Panel,
    Button,
    Dropdown,
    InputText,
    DataTable,
    Column,
    RadioButton,
    Paginator,
    ToastService,
    Toast
  },
  data() {
    return {
      ordenInventario: 'stock_asc',

      opcionesOrden: [
        {
          label: 'Nombre del producto (A - Z)',
          value: 'nombre_asc'
        },
        {
          label: 'Menor a mayor stock',
          value: 'stock_asc'
        },
        {
          label: 'Mayor a menor stock',
          value: 'stock_desc'
        }
      ],
      arrayAlmacenesColumnas: [],
      mostrarLabel: true,
      isLoading: false,
      arrayInventario: [],
      arrayAlmacenes: [],
      AlmacenSeleccionado: 1,
      idalmacen: 0,
      tipoSeleccionado: "item",
      modalImportar: 0,
      pagination: {
        total: 0,
        current_page: 0,
        per_page: 0,
        last_page: 0,
        from: 0,
        to: 0,
      },
      offset: 3,
      criterio: "nombre",
      buscar: "",
      idrol: null,
    };
  },
  computed: {
    isActived: function () {
      return this.pagination.current_page;
    },
    //Calcula los elementos de la paginación
    pagesNumber: function () {
      if (!this.pagination.to) {
        return [];
      }

      var from = this.pagination.current_page - this.offset;
      if (from < 1) {
        from = 1;
      }

      var to = from + this.offset * 2;
      if (to >= this.pagination.last_page) {
        to = this.pagination.last_page;
      }

      var pagesArray = [];
      while (from <= to) {
        pagesArray.push(from);
        from++;
      }
      return pagesArray;
    },
  },
  methods: {
    toastSuccess(mensaje) {
      this.$toast.add({
        severity: "success",
        summary: "Éxito",
        detail: mensaje,
        life: 2000,
      });
    },
    toastError(mensaje) {
      this.$toast.add({
        severity: "error",
        summary: "Error",
        detail: mensaje,
        life: 2000,
      });
    },
    toastWarning(mensaje) {
      this.$toast.add({
        severity: "warn",
        summary: "Advertencia",
        detail: mensaje,
        life: 2000,
      });
    },
    toastInfo(mensaje) {
      this.$toast.add({
        severity: "info",
        summary: "Información",
        detail: mensaje,
        life: 2000,
      });
    },
    async cambiarOrdenInventario() {
      await this.listarInventario(1, this.buscar, "");
    },
    async descargarArchivoReporte(url, nombreArchivo) {
      this.isLoading = true;

      try {
        const response = await axios.get(url, {
          responseType: 'blob'
        });

        const blob = new Blob([response.data]);
        const link = document.createElement('a');

        link.href = window.URL.createObjectURL(blob);
        link.download = nombreArchivo;

        document.body.appendChild(link);
        link.click();
        document.body.removeChild(link);

        window.URL.revokeObjectURL(link.href);

        this.toastSuccess('La descarga del reporte ha comenzado correctamente.');

      } catch (error) {
        console.error(error);
        this.toastError('Error al generar el reporte.');
      } finally {
        this.isLoading = false;
      }
    },
    async exportarInventario() {
  if (this.idrol == 2) {
    this.toastWarning(
      "Esta acción solo está permitida para Administradores."
    );
    return;
  }

  if (!this.AlmacenSeleccionado) {
    this.toastWarning("Debe seleccionar un almacén.");
    return;
  }

  const result = await Swal.fire({
    title: 'En qué formato desea exportar',
    icon: 'question',
    showCancelButton: true,
    showDenyButton: true,
    confirmButtonText: '<i class="pi pi-file-excel"></i> Excel',
    denyButtonText: '<i class="pi pi-file-pdf"></i> PDF',
    cancelButtonText: 'Cancelar',
    customClass: {
      confirmButton: 'swal2-confirm-excel',
      denyButton: 'swal2-deny-pdf',
      cancelButton: 'swal2-cancel-cancelar',
    },
  });

  if (!result.isConfirmed && !result.isDenied) {
    return;
  }

  const modo = this.tipoSeleccionado;
  const idAlmacen = this.AlmacenSeleccionado;

  // Obtener almacén seleccionado
  const almacenSeleccionado = this.arrayAlmacenes.find(
    a => Number(a.id) === Number(idAlmacen)
  );

  const nombreAlmacen = almacenSeleccionado
    ? almacenSeleccionado.nombre_almacen
    : 'Desconocido';

  // Parámetros del reporte
  const parametros = new URLSearchParams({
    modo: modo,
    idAlmacen: idAlmacen,
    buscar: this.buscar || '',
    orden: this.ordenSeleccionado || 'stock_asc'
  });

  // Fecha del archivo
  const fecha = new Date();

  const fechaFormato =
    `${String(fecha.getDate()).padStart(2, '0')}_` +
    `${String(fecha.getMonth() + 1).padStart(2, '0')}_` +
    `${fecha.getFullYear()}`;

  const nombreArchivoLimpio = nombreAlmacen
    .replace(/[^a-zA-Z0-9_-]/g, '_')
    .replace(/_+/g, '_');

  if (result.isConfirmed) {

    const url =
      `/inventario/exportar-excel?${parametros.toString()}`;

    const filename =
      `reporteInventario_${nombreArchivoLimpio}_${fechaFormato}.xlsx`;

    await this.descargarArchivoReporte(url, filename);

  } else if (result.isDenied) {

    const url =
      `/inventario/exportar-pdf?${parametros.toString()}`;

    const filename =
      `reporteInventario_${nombreArchivoLimpio}_${fechaFormato}.pdf`;

    await this.descargarArchivoReporte(url, filename);
  }
},
    handleResize() {
      this.mostrarLabel = window.innerWidth > 768; // cambia según breakpoint deseado
    },
    async buscarInventario() {
      try {
        if (this.searchTimeout) {
          clearTimeout(this.searchTimeout);
        }

        this.searchTimeout = setTimeout(async () => {
          this.isLoading = true; // Activar loading
          await this.listarInventario(1, this.buscar, this.criterio);
          setTimeout(() => {
            this.isLoading = false; // Desactivar loading
          }, 500);
        }, 300);
      } catch (error) {
        console.error("Error en la búsqueda:", error);
        this.isLoading = false;
      }
    },
    resetBusqueda() {
      this.buscar = ""; // Limpiar input
      this.listarInventario(1, "", ""); // Llamar con valores vacíos
      this.toastSuccess("Búsqueda reiniciada, mostrando todos los registros."); // Feedback al usuario
    },
    onPageChange(event) {
      const page = Math.floor(event.first / event.rows) + 1;
      this.cambiarPagina(page, this.buscar, this.criterio);
    },
    abrirModalImportar() {
      if (this.idrol == 2) {
        this.toastWarning("Esta acción solo está permitida para Administradores.");
        return;
      }
      this.modalImportar = 1;
    },
    cerrarModalImportar() {
      this.modalImportar = 0;
      this.listarInventario(1, "", "nombre");
    },
    async cambiarPagina(page, buscar, criterio) {
      let me = this;
      try {
        me.pagination.current_page = page;
        await me.listarInventario(page, buscar, criterio);
      } catch (error) {
        console.error("Error al cambiar de página:", error);
        Swal.fire("Error", "No se pudo cambiar de página", "error");
      }
    },

    async listarInventario(page, buscar, criterio) {
      let me = this;

      try {
        let url =
          "/inventarios/itemLote/" +
          me.tipoSeleccionado +
          "?idAlmacen=" +
          me.almacenSeleccionado +
          "&buscar=" +
          encodeURIComponent(buscar || "") +
          "&criterio=" +
          encodeURIComponent(criterio || "") +
          "&orden=" +
          encodeURIComponent(me.ordenInventario) +
          "&page=" +
          page;

        const response = await axios.get(url);
        const respuesta = response.data;

        me.arrayInventario = respuesta.inventarios.data;
        me.pagination = respuesta.pagination;

        me.arrayAlmacenesColumnas = Array.isArray(respuesta.almacenes_columnas)
          ? respuesta.almacenes_columnas
          : [];

      } catch (error) {
        console.error(error);
        Swal.fire("Error", "No se pudo cargar el inventario", "error");
      }
    },
    obtenerIdrol() {
      if (window.userData && window.userData.rol !== undefined) {
        this.idrol = window.userData.rol;
      }
    },
    async selectAlmacen() {
      let me = this;
      try {
        const url = "/almacen/selectAlmacen";
        const response = await axios.get(url);

        const respuesta = response.data;
        me.arrayAlmacenes = respuesta.almacenes;

        // Selecciona el primer almacén si hay al menos uno
        if (me.arrayAlmacenes.length > 0) {
          me.AlmacenSeleccionado = me.arrayAlmacenes[0].id;
          await me.getDatosAlmacen(); // 👈 Dispara manualmente después de asignar
        }
      } catch (error) {
        console.error("Error al cargar almacenes:", error);
        Swal.fire("Error", "No se pudieron cargar los almacenes", "error");
      }
    },

    async getDatosAlmacen() {
      let me = this;

      try {
        if (!me.AlmacenSeleccionado) {
          return;
        }

        me.isLoading = true;

        me.almacenSeleccionado = me.AlmacenSeleccionado;
        me.idalmacen = Number(me.AlmacenSeleccionado);

        await me.listarInventario(1, me.buscar, "");

        // Obtener nombre del almacén
        const almacen = me.arrayAlmacenes.find(
          a => a.id == me.AlmacenSeleccionado
        );

        const nombreAlmacen = almacen
          ? almacen.nombre_almacen
          : "seleccionado";

        me.toastSuccess(`Inventario actualizado: ${nombreAlmacen}`);

      } catch (error) {
        console.error("Error al obtener datos del almacén:", error);
        Swal.fire(
          "Error",
          "No se pudieron cargar los datos del almacén",
          "error"
        );
      } finally {
        me.isLoading = false;
      }
    },
    async cambiarTipo() {
      try {
        this.isLoading = true; // Activar loading
        await this.getDatosAlmacen();
      } catch (error) {
        console.error("Error al cambiar tipo de vista:", error);
        Swal.fire("Error", "No se pudo cambiar el tipo de vista", "error");
      } finally {
        setTimeout(() => {
          this.isLoading = false; // Desactivar loading
        }, 100);
      }
    },
    //--------------------------------------
  },
  async mounted() {
    this.handleResize();
    window.addEventListener("resize", this.handleResize);
    try {
      this.isLoading = true; // Activar loading al iniciar
      this.obtenerIdrol(); // Llamar síncronamente
      await this.selectAlmacen(); // Esperar selectAlmacen que es async
    } catch (error) {
      console.error("Error en la carga inicial:", error);
      Swal.fire("Error", "Error al cargar los datos iniciales", "error");
    } finally {
      this.isLoading = false; // Desactivar loading cuando todo termina
    }
  },
  beforeUnmount() {
    window.removeEventListener("resize", this.handleResize);
  },
};
</script>
<style scoped>
/* 🔹 Estilo más pequeño para todos los Toasts */
.p-toast {
  width: 300px !important;
  /* más angosto */
  font-size: 0.75rem !important;
  /* texto más pequeño */
}

.p-toast-message {
  padding: 0.6rem 0.8rem !important;
  /* menos espacio interno */
  border-radius: 6px !important;
}

.p-toast-message-content {
  gap: 0.4rem !important;
  /* reduce separación entre ícono y texto */
}

.p-toast-message-text {
  line-height: 1.2;
}

.p-toast-summary {
  font-weight: 600;
  font-size: 0.85rem !important;
}

.p-toast-detail {
  font-size: 0.8rem !important;
  opacity: 0.9;
}

/* 🔹 Ícono más pequeño */
.p-toast-icon {
  font-size: 1rem !important;
}

/* 🔹 Márgenes y posición */
.p-toast-top-right {
  top: 1rem !important;
  right: 1rem !important;
}

.info-tip {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-bottom: 12px;
  padding: 8px 12px;
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 8px;
  font-size: 12px;
  color: #475569;
}

.info-tip i {
  color: #3b82f6;
  font-size: 14px;
  flex-shrink: 0;
}

/* Estilo de tabla con scroll horizontal */
.tabla-pro {
  width: 100%;
  white-space: nowrap;
  /* evita salto de columnas */
  overflow-x: auto;
}

.tabla-pro .p-datatable-wrapper {
  overflow-x: auto;
}

.tabla-pro th,
.tabla-pro td {
  text-align: center;
  vertical-align: middle;
  font-size: 0.85rem;
  padding: 0.5rem;
}

/* DataTable Responsive */
>>>.p-datatable {
  font-size: 0.75rem;
}

>>>.p-datatable .p-datatable-tbody>tr>td {
  padding: 0.4rem;
  word-break: break-word;
  text-align: left;
}

>>>.p-datatable .p-datatable-thead>tr>th {
  padding: 0.35rem 0.4rem;
  font-size: 0.75rem;
}

/* =========================================
   DROPDOWNS
========================================= */

.dropdown-full {
  width: 100% !important;
  max-width: 100%;
  min-width: 0 !important;
  box-sizing: border-box;
}

/* Input dentro del dropdown */
.dropdown-full>>>.p-dropdown-label {
  padding: 6px 8px !important;
  font-size: 0.8rem;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

/* Flecha del dropdown */
.dropdown-full>>>.p-dropdown-trigger {
  width: 2rem !important;
  flex-shrink: 0;
}

/* Borde del dropdown */
.dropdown-full {
  border: 1px solid #ccc;
  transition: border 0.2s;
}

/* Borde al focus */
.dropdown-full.p-focus {
  border-color: #0ea5e9;
  box-shadow: 0 0 0 0.15rem rgba(14, 165, 233, 0.25);
}

/* Opciones del panel */
.dropdown-full>>>.p-dropdown-panel .p-dropdown-item {
  font-size: 0.8rem !important;
  padding: 6px 10px !important;
  min-height: auto !important;
}


/* 🔹 Input principal (Buscar Producto) */
.input-full {
  width: 100%;
  font-size: 0.8rem;
  padding: 6px 8px;
  border-radius: 6px 0 0 6px;
  box-sizing: border-box;
}

/* Ajuste para InputText de PrimeVue */
.input-full>>>.p-inputtext {
  width: 100% !important;
  font-size: 0.8rem;
  padding: 6px 8px;
  border-radius: 6px 0 0 6px;
}

/* 🔹 Botones pequeños */
.btn-sm {
  font-size: 0.8rem;
  padding: 0.3rem 0.7rem;
  border-radius: 6px;
  line-height: 1.1;
}

.btn-sm .pi {
  font-size: 0.75rem;
  margin-right: 4px;
}

/* 🔹 Botones pequeños inputs */
.btn-sm-input {
  font-size: 0.8rem;
  padding: 0.5rem 0.9rem;
  border-radius: 6px;
  line-height: 1.1;
}

.btn-sm-input .pi {
  font-size: 0.65rem;
  margin-right: 4px;
}

.swal2-confirm-excel {
  background-color: #22c55e !important;
  border-color: #22c55e !important;
  color: #fff !important;
  font-weight: bold;
}

.swal2-deny-pdf {
  background-color: #dc2626 !important;
  border-color: #dc2626 !important;
  color: #fff !important;
  font-weight: bold;
}

.swal2-cancel-cancelar {
  background-color: #6b7280 !important;
  border-color: #6b7280 !important;
  color: #fff !important;
  font-weight: bold;
}

/* Arreglar icono de lupa - Centrado perfecto */
.search-bar .p-input-icon-left {
  position: relative;
  width: 100%;
}

.search-bar .p-input-icon-left i {
  position: absolute;
  left: 0.75rem;
  top: 0;
  bottom: 0;
  margin: auto 0;
  height: 1rem;
  z-index: 2;
  color: #6c757d;
  pointer-events: none;
  display: flex;
  align-items: center;
  line-height: 1;
}

.search-bar .p-input-icon-left .p-inputtext {
  padding-left: 2.5rem !important;
  width: 100%;
}

/* Panel Content Spacing */
>>>.p-panel .p-panel-content {
  padding: 1rem;
}

>>>.p-panel .p-panel-header {
  padding: 0.75rem 1rem;
  background: #f8fafc;
  border-bottom: 1px solid #e5e7eb;
}

>>>.p-panel .p-panel-header .p-panel-title {
  font-weight: 600;
}

.panel-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
  width: 100%;
}

.panel-title-section {
  display: flex;
  align-items: center;
}

.panel-title {
  margin: 0;
  padding-left: 5px;
}

.panel-actions {
  display: flex;
  align-items: center;
}

/* =========================================
   CONTENEDOR DE FILTROS
========================================= */

.filters-container {
  margin-bottom: 1rem;
  padding: 1rem;
  background-color: #f8f9fa;
  border-radius: 0.375rem;
  border: 1px solid #dee2e6;
  width: 100%;
  max-width: 100%;
  min-width: 0;
  box-sizing: border-box;
}

.filter-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) auto;
  align-items: end;
  gap: 1rem;
  width: 100%;
  min-width: 0;
}

.filter-group-almacen,
.filter-group-modo {
  width: 100%;
  min-width: 0;
}

.filter-group-actions {
  display: flex;
  flex-direction: column;
  min-width: 0;
}

.panel-actions {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.filter-label {
  display: block;
  font-size: 0.75rem;
  font-weight: 600;
  margin-bottom: 0.4rem;
  color: #6b7280;
  text-transform: uppercase;
}


.radio-group {
  display: flex;
  gap: 1rem;
  align-items: center;
}

.p-field-radiobutton {
  display: flex;
  align-items: center;
  gap: 0.5rem;
}

.p-field-radiobutton label {
  font-size: 0.875rem;
  color: #495057;
  cursor: pointer;
}

/* Toolbar Responsive - Mantener en una línea */
.toolbar-container {
  display: flex;
  justify-content: space-between;
  align-items: center;
  margin-bottom: 10px;
  gap: 0.75rem;
  flex-wrap: nowrap;
}

.toolbar {
  display: flex;
  align-items: center;
  justify-content: flex-end;
  gap: 10px;
  flex-shrink: 0;
}

.search-bar {
  flex-grow: 1;
  display: flex;
  align-items: center;
  justify-content: flex-start;
  min-width: 0;
  margin-right: 1rem;
}


/* =========================================
   TABLETS
========================================= */

@media (max-width: 1024px) {

  >>>.p-datatable {
    font-size: 0.85rem;
  }

  .filter-row {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 0.75rem;
  }

  .filter-group-almacen,
  .filter-group-modo {
    width: 100%;
    min-width: 0;
  }

  .filter-group-actions {
    grid-column: 1 / -1;
    width: 100%;
  }

  .panel-actions {
    justify-content: flex-end;
  }
}

/* =========================================
   CELULARES
========================================= */

@media (max-width: 768px) {

  .toolbar .p-button .p-button-label {
    display: none;
  }

  .toolbar-container {
    gap: 0.5rem;
  }

  .filters-container {
    padding: 0.75rem;
  }

  /* Distribución vertical de los filtros */
  .filter-row {
    grid-template-columns: minmax(0, 1fr);
    gap: 0.75rem;
    align-items: stretch;
  }

  .filter-group-almacen,
  .filter-group-modo,
  .filter-group-actions {
    width: 100%;
    min-width: 0;
  }

  .filter-group-actions {
    grid-column: auto;
  }

  .panel-actions {
    width: 100%;
    justify-content: stretch;
  }

  /* Botón de exportación al ancho completo */
  .panel-actions>>>.p-button {
    flex: 1;
    width: 100%;
    justify-content: center;
  }

  .radio-group {
    flex-direction: row;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
  }

  .p-field-radiobutton {
    margin: 0;
  }

  .p-field-radiobutton label {
    font-size: 0.8rem;
  }

  >>>.p-datatable {
    font-size: 0.8rem;
  }

  >>>.p-datatable .p-datatable-tbody>tr>td {
    padding: 0.4rem 0.3rem;
  }

  >>>.p-datatable .p-datatable-thead>tr>th {
    padding: 0.5rem 0.3rem;
    font-size: 0.75rem;
  }

  >>>.p-button-sm {
    font-size: 0.75rem !important;
    padding: 0.375rem 0.5rem !important;
    min-width: auto !important;
  }

  .toolbar>>>.p-button-sm {
    font-size: 0.75rem !important;
    padding: 0.375rem 0.5rem !important;
  }

  .search-bar .p-inputtext-sm {
    padding: 0.35rem 0.5rem 0.35rem 2.5rem !important;
    font-size: 0.85rem !important;
  }

  >>>.p-dropdown {
    font-size: 0.9rem;
  }
}
/* =========================================
   CELULARES PEQUEÑOS (HASTA 480px)
========================================= */

@media (max-width: 480px) {

  .toolbar .p-button .p-button-label {
    display: none;
  }

  .toolbar-container {
    gap: 0.4rem;
    flex-wrap: nowrap;
  }

  .toolbar {
    flex-shrink: 0;
    min-width: 0;
  }

  .search-bar {
    flex: 1;
    min-width: 0;
  }

  /* Contenedor de filtros */
  .filters-container {
    padding: 0.65rem;
    width: 100%;
    max-width: 100%;
    min-width: 0;
    box-sizing: border-box;
  }

  /* Distribución vertical */
  .filter-row {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    align-items: stretch;
    gap: 0.65rem;
    width: 100%;
    min-width: 0;
  }

  /* Grupos de filtros */
  .filter-group-almacen,
  .filter-group-modo,
  .filter-group-actions {
    width: 100%;
    min-width: 0;
    margin-left: 0;
  }

  .filter-group-actions {
    grid-column: auto;
  }

  /* Dropdowns */
  .dropdown-full {
    width: 100% !important;
    max-width: 100%;
    min-width: 0 !important;
  }

  .dropdown-full>>>.p-dropdown-label {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 0.8rem;
  }

  /* Panel de acciones */
  .panel-actions {
    display: flex;
    flex-wrap: wrap;
    gap: 0.4rem;
    width: 100%;
  }

  /* Botones al ancho completo */
  .panel-actions>>>.p-button {
    flex: 1;
    width: 100% !important;
    justify-content: center;
  }

  /* Etiquetas */
  .filter-label {
    font-size: 0.7rem;
    margin-bottom: 0.25rem;
  }

  /* Radio buttons */
  .radio-group {
    flex-direction: row;
    align-items: center;
    gap: 0.5rem;
    flex-wrap: wrap;
  }

  .p-field-radiobutton label {
    font-size: 0.75rem;
  }

  /* Toolbar */
  .toolbar>>>.p-button-sm {
    font-size: 0.75rem !important;
    padding: 0.375rem 0.5rem !important;
  }

  /* Buscador */
  .search-bar .p-inputtext-sm {
    padding: 0.3rem 0.5rem 0.3rem 2.5rem !important;
    font-size: 0.8rem !important;
    width: 100%;
    min-width: 0;
    box-sizing: border-box;
  }

  /* DataTable */
  >>>.p-datatable {
    font-size: 0.75rem;
  }

  >>>.p-datatable .p-datatable-tbody>tr>td {
    padding: 0.3rem 0.2rem;
  }

  >>>.p-datatable .p-datatable-thead>tr>th {
    padding: 0.4rem 0.2rem;
    font-size: 0.7rem;
  }

  >>>.p-dropdown {
    font-size: 0.85rem;
  }
}

/* Paginator Responsive */
@media (max-width: 768px) {
  >>>.p-paginator {
    flex-wrap: wrap !important;
    justify-content: center;
    font-size: 0.85rem;
    padding: 0.5rem;
  }

  >>>.p-paginator .p-paginator-page,
  >>>.p-paginator .p-paginator-next,
  >>>.p-paginator .p-paginator-prev,
  >>>.p-paginator .p-paginator-first,
  >>>.p-paginator .p-paginator-last {
    min-width: 32px !important;
    height: 32px !important;
    font-size: 0.85rem !important;
    padding: 0 6px !important;
    margin: 2px !important;
  }
}

@media (max-width: 480px) {
  >>>.p-paginator {
    font-size: 0.8rem;
    padding: 0.4rem;
  }

  >>>.p-paginator .p-paginator-page,
  >>>.p-paginator .p-paginator-next,
  >>>.p-paginator .p-paginator-prev,
  >>>.p-paginator .p-paginator-first,
  >>>.p-paginator .p-paginator-last {
    min-width: 28px !important;
    height: 28px !important;
    font-size: 0.8rem !important;
    padding: 0 4px !important;
    margin: 1px !important;
  }
}

/* Estilos del loader */
.loading-overlay {
  position: fixed;
  top: 0;
  left: 0;
  width: 100%;
  height: 100%;
  background-color: rgba(0, 0, 0, 0.5);
  display: flex;
  justify-content: center;
  align-items: center;
  z-index: 9999;
}

.loading-container {
  display: flex;
  flex-direction: column;
  align-items: center;
  background-color: rgba(0, 0, 0, 0.3);
  backdrop-filter: blur(5px);
  padding: 30px;
  border-radius: 15px;
}

.spinner {
  width: 80px;
  height: 80px;
  border: 4px solid rgba(255, 255, 255, 0.2);
  border-radius: 50%;
  border-top: 4px solid rgba(255, 255, 255, 0.9);
  animation: spin 1s linear infinite;
}

.loading-text {
  margin-top: 20px;
  color: rgba(255, 255, 255, 0.9);
  letter-spacing: 3px;
  font-size: 14px;
}

@keyframes spin {
  0% {
    transform: rotate(0deg);
  }

  100% {
    transform: rotate(360deg);
  }
}
</style>
