# CRM Backend Service Refactoring Plan

currently in `crm-dev/backend/services/` are **not correctly implemented as service classes**. They are currently just collections of procedural functions that still heavily rely on global HTTP state (`$_POST`, `$_GET`), output HTTP headers, and call `exit;`. This violates the separation of concerns expected in a decoupled architecture.

The goal is to convert these procedural scripts into true, dedicated Object-Oriented service classes that are injected with the database connection and only handle business logic and data access, leaving the HTTP request/response handling to the frontend controllers.

## Proposed Changes

We will refactor the following modules one by one. For each module, we will:
1.  **Refactor the Backend Service**: Convert the procedural file into a true PHP `class` (e.g., `class CourseService`). Ensure methods accept parameters (rather than reading `$_POST` or `$_GET`) and return data or throw exceptions (rather than calling `header()` and `exit`).
2.  **Refactor the Frontend Controller**: Update the corresponding `frontend/*.php` file to instantiate the new class, pass the required data from the HTTP request, and handle the HTTP response (redirects, flash messages, or JSON).

### 1. Course Management (`courses.php` & `CourseService.php`)
#### [MODIFY] [CourseService.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/backend/services/CourseService.php)
- Convert to `class CourseService` with a constructor that takes `PDO $db`.
- Remove `handleCourseActions()`. Create separate methods: `createCourse(array $data)`, `updateCourse(int $id, array $data)`, and `deleteCourse(int $id)`.
- Keep `getCourseForEdit(int $id)` and `getAllCoursesWithStats()` as class methods.

#### [MODIFY] [courses.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/frontend/courses.php)
- Instantiate `$courseService = new CourseService($db);`.
- Move the POST/GET request handling, flash message setting, and redirect logic into this controller file.

### 2. Shipping Management (`shipping.php` & `ShippingService.php`)
#### [MODIFY] [ShippingService.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/backend/services/ShippingService.php)
- Convert to `class ShippingService`.
- Replace `handleShippingStatusUpdate()` and `handleShippingAddressUpdate()` with pure methods like `updateShippingStatus(int $apptId, string $status)` and `updateShippingAddress(int $apptId, array $addressData)`.
- Convert `handleAppointmentAction()` into `archiveAppointment()` and `deleteAppointment()`.

#### [MODIFY] [shipping.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/frontend/shipping.php)
- Fix the existing bug (`$stmt->execute($params)`) by properly calling `$shippingService->getShippingList($statusFilter, $search)`.
- Handle AJAX requests and HTTP redirects explicitly in the controller.

### 3. WooCommerce Products (`woo_products.php` & `WooProductsService.php`)
#### [MODIFY] [WooProductsService.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/backend/services/WooProductsService.php)
- Convert to `class WooProductsService`.
- Break `handleWooProductActions()` into `createProduct()`, `updateProduct()`, and `deleteProduct()`.

#### [MODIFY] [woo_products.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/frontend/woo_products.php)
- Update to handle the HTTP logic and instantiate the class.

### 4. Data Exports (`export.php` & `ExportService.php`)
#### [MODIFY] [ExportService.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/backend/services/ExportService.php)
- Convert to `class ExportService`.
- Remove `header()` and `fopen('php://output')` from the service. The service method `exportData(string $type, array $filters, $outputStream)` should write to the provided stream.

#### [MODIFY] [export.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/frontend/export.php)
- Handle the HTTP headers for CSV download and pass `php://output` to the service.

### 5. Notes (`notes.php` & `NoteService.php`)
#### [MODIFY] [NoteService.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/backend/services/NoteService.php)
- Convert to `class NoteService` with a pure `addNote(int $leadId, string $note)` method.

#### [MODIFY] [notes.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/frontend/notes.php)
- Handle the `php://input` JSON parsing, call the service, and output the JSON response.

### 6. Print Labels (`print_labels.php` & `PrintLabelService.php`)
#### [MODIFY] [PrintLabelService.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/backend/services/PrintLabelService.php)
- Convert to `class PrintLabelService` with a `getLabels(array $apptIds, string $printType)` method.

#### [MODIFY] [print_labels.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/frontend/print_labels.php)
- Parse `$_POST` and call the service method.

### 7. Reports (`reports.php`, `report_form_messages.php` & `ReportService.php`)
#### [MODIFY] [ReportService.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/backend/services/ReportService.php)
- Convert to `class ReportService`.

#### [MODIFY] [reports.php] & [report_form_messages.php]
- Instantiate `$reportService = new ReportService($db);` and update method calls.

### 8. Invoice PDF Diagnostics (`invoice_pdf_diag.php` & `InvoiceService.php`)
#### [MODIFY] [InvoiceService.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/backend/services/InvoiceService.php)
- Convert to `class InvoiceService`.

#### [MODIFY] [invoice_pdf_diag.php](file:///c:/Users/amitk/OneDrive/Desktop/New%20folder/crm-dev/frontend/invoice_pdf_diag.php)
- Instantiate `$invoiceService = new InvoiceService($db);` and update method calls.

## Execution Plan

I propose tackling this systematically, starting with **CourseService** and **ShippingService** as the first batch. This will allow us to establish the pattern for the true Object-Oriented service classes before moving through the rest of the list.

## Open Questions

- Should the classes be placed in a namespace (e.g., `CRM\Services`)? Given the current architecture, I will assume a non-namespaced standard class `class CourseService` unless you specify otherwise.
