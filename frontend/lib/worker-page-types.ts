/** WorkerController JSON contract; salary and monetary values remain server-owned. */
import type {UiNumber} from "./shipment-page-types";
export type WorkerEditor={employee_no:string|null;worker_name:string;phone:string|null;email:string|null;job_title:string|null;department:string|null;salary_type:string|null;salary_rate:UiNumber;hire_date:string|null;end_date:string|null;national_id:string|null;iqama_number:string|null;passport_number:string|null;nationality:string|null;birth_date:string|null;bank_name:string|null;iban:string|null;emergency_contact:string|null;emergency_phone:string|null;contract_type:string|null;worker_status:string|null;photo:string|null;notes:string|null};
export type WorkerRow=WorkerEditor&{id:number};
export type WorkerLoan={loan_date:string;amount:UiNumber;payment_method:string;notes?:string|null};
export type WorkerCommission={id:number;commission_date:string;amount:UiNumber;status:string|null;notes?:string|null;journal_entry_id?:number|null;voucher_id?:number|null};
export type WorkerAttendance={attendance_date:string;check_in?:string|null;check_out?:string|null;work_hours?:UiNumber;overtime_hours?:UiNumber;status:string};
export type WorkerSalaryLine={salary_month:string;basic_amount:UiNumber;loan_deduction:UiNumber;net_salary:UiNumber;payment_status:string};
export type WorkerDetail={worker:WorkerRow;loans:WorkerLoan[];commissions:WorkerCommission[];attendance:WorkerAttendance[];salary_lines:WorkerSalaryLine[];summary?:{total_loans?:UiNumber;total_commissions?:UiNumber;total_net_salary?:UiNumber}};
