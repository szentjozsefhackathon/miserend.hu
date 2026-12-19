import {ComponentFixture, TestBed} from '@angular/core/testing';
import {provideHttpClient} from '@angular/common/http';
import {HttpTestingController, provideHttpClientTesting} from '@angular/common/http/testing';
import {provideTranslateService} from '@ngx-translate/core';
import {BehaviorSubject, of} from 'rxjs';

import {ChurchCalendarComponent} from './church-calendar.component';
import {EventViewerDialogComponent} from '../event-viewer-dialog/event-viewer-dialog.component';
import {AddFullEventDialogComponent} from '../add-full-event-dialog/add-full-event-dialog.component';
import {PeriodService} from '../../services/period.service';
import {SpinnerService} from '../../services/spinner.service';
import {MatSnackBarService} from '../../services/mat-snack-bar.service';
import {UserService} from '../../services/user.service';
import {EditConfirmationService} from '../../services/edit-confirmation.service';
import {Church} from '../../model/church';
import {Mass} from '../../model/mass';
import {DialogEvent} from '../../model/dialog-event';
import {Rite} from '../../enum/rites';
import {Day} from '../../enum/day';
import {DialogResponse} from '../../enum/dialog-response';

/**
 * #ISSUE: a szerverről betöltött mise változatlan mentéséből a #1027 javítása után is javaslat lesz,
 * mert a tárolt ismétlődési szabály sosem egyezik a szerkesztő által újraépítettel:
 *
 *  - a MySQL a JSON-oszlop kulcsait rendezve adja vissza (`freq`, `until`, `dtstart`, …),
 *    a szerkesztő `dtstart`, `until`, `freq` sorrendben rakja össze;
 *  - a régi adatok `until`-ja `…T23:59:59` (a fejlesztői adatbázis 11 570 szabályából
 *    11 178), a szerkesztő az időszak végét küldi `…T23:59` alakban, Adventnél egy nappal
 *    korábbi dátummal (12-24 helyett 12-23);
 *  - a régi sorok null megjegyzése és típuslistája helyett a szerkesztő ''-t és []-t küld.
 *
 * Az időszakokat a valódi PeriodService adja a szerver válaszából, a végdátumot is ő
 * igazítja (`adjustEndDates`), ahogy élesben. A misék a fejlesztői adatbázis sorai alapján.
 */

const LISTABOL = 'a mise-listából';
const NAPTARBOL = 'a naptárból';

/** A `GET calendar/periods` válasza (`CalGeneratedPeriod`: a `endDate` kizáró). */
const IDOSZAKOK = {
  periods: [
    {id: 10, name: 'Egész évben', weight: 1, startMonthDay: null, endMonthDay: null, startPeriodId: 1, endPeriodId: 2,
      allInclusive: true, multiDay: true, specialType: null, selectable: 1, color: '#807e7e'},
    {id: 15, name: 'Advent', weight: 12, startMonthDay: null, endMonthDay: null, startPeriodId: 14, endPeriodId: 16,
      allInclusive: null, multiDay: true, specialType: null, selectable: 1, color: '#6A0DAD'},
    {id: 22, name: 'Karácsony', weight: 13, startMonthDay: '12-24', endMonthDay: '12-26', startPeriodId: null,
      endPeriodId: null, allInclusive: true, multiDay: true, specialType: 'CHRISTMAS', selectable: 1, color: '#FFE650'},
    {id: 38, name: 'Pünkösdhétfő', weight: 15, startMonthDay: null, endMonthDay: null, startPeriodId: null,
      endPeriodId: null, allInclusive: null, multiDay: false, specialType: null, selectable: 1, color: null},
  ],
  generatedPeriods: [
    {id: 790, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2026-01-01', endDate: '2027-01-01', color: '#CCCCCC'},
    {id: 792, periodId: 15, name: 'Advent', weight: 12, startDate: '2026-11-29', endDate: '2026-12-24', color: '#6A0DAD'},
    {id: 764, periodId: 22, name: 'Karácsony', weight: 13, startDate: '2026-12-24', endDate: '2026-12-27', color: '#FFE650'},
    {id: 786, periodId: 38, name: 'Pünkösdhétfő', weight: 15, startDate: '2026-05-25', endDate: '2026-05-26', color: null},
  ],
};

const templom: Church = {id: 1, name: 'Teszt templom', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: []};

/** A szerver alakja (`CalModel::toArray`): minden oszlop kulcsa, a NULL is. */
function szerverrol(mezok: Partial<Mass>): Mass {
  return {
    id: 0, churchId: 1, externalCalendarId: null, periodId: null, title: 'Szentmise', types: [],
    rite: Rite.ROMAN_CATHOLIC, startDate: '', duration: null, rrule: null, experiod: null, manualExperiod: null,
    exdate: null, lang: 'hu', comment: '', locationLat: null, locationLon: null, locationName: null, imported: false,
    ...mezok,
  } as Mass;
}

/** Hétköznapi roráté Adventben. A régi `until` 12-24, a szerkesztőé 12-23 (az időszak vége). */
const advent = () => szerverrol({
  id: 97874, periodId: 15, startDate: '2026-11-29T07:00:00', comment: 'rorate',
  rrule: {freq: 'weekly', until: '2026-12-24T23:59:59', dtstart: '2026-11-29T07:00:00',
    byweekday: [Day.MO, Day.TU, Day.WE, Day.FR]} as any,
});

const ESETEK: [string, () => Mass][] = [
  ['Advent: régi until, egy nappal későbbi dátummal', advent],
  ['Egész évben: régi until, ugyanarra a napra', () => szerverrol({
    id: 97904, periodId: 10, startDate: '2026-01-01T08:00:00', experiod: [15], comment: 'idősek miséje',
    rrule: {freq: 'weekly', until: '2026-12-31T23:59:59', dtstart: '2026-01-01T08:00:00', byweekday: [Day.SU]} as any,
  })],
  ['Karácsony, éjféli mise dec. 25-én: régi until', () => szerverrol({
    id: 98491, periodId: 22, startDate: '2026-12-24T00:01:00', comment: 'Éjféli mise',
    rrule: {freq: 'monthly', until: '2026-12-26T23:59:59', bymonth: 12, dtstart: '2026-12-24T00:01:00', bymonthday: [25]} as any,
  })],
  ['a szerkesztő mentette, csak a kulcsok sorrendje más', () => szerverrol({
    id: 97999, periodId: 10, startDate: '2026-01-01T07:30:00',
    rrule: {freq: 'weekly', until: '2026-12-31T23:59', dtstart: '2026-01-01T07:30:00',
      byweekday: [Day.MO, Day.WE, Day.FR, Day.SA, Day.SU]} as any,
  })],
  ['null megjegyzés és típuslista', () => szerverrol({
    id: 97906, periodId: 10, startDate: '2026-01-01T10:00:00', comment: null, types: null,
    rrule: {freq: 'weekly', until: '2026-12-31T23:59', dtstart: '2026-01-01T10:00:00', byweekday: [Day.SU]} as any,
  })],
  ['egynapos időszak, egyetlen alkalom régi until-lal', () => szerverrol({
    id: 117160, periodId: 38, startDate: '2026-05-25T10:00:00',
    rrule: {freq: 'yearly', count: 1, until: '2026-05-25T23:59:59', dtstart: '2026-05-25T10:00:00'} as any,
  })],
];

describe('a tárolt szabályú mise változatlan mentése (#ISSUE)', () => {

  let fixture: ComponentFixture<ChurchCalendarComponent>;
  let component: ChurchCalendarComponent;
  let http: HttpTestingController;
  let snackBar: jasmine.SpyObj<MatSnackBarService>;

  beforeEach(async () => {
    // A valódi PeriodService a szerver válaszával; a naptár kirajzolását nem kérem tőle.
    const valodi = new PeriodService({get: () => of(IDOSZAKOK)} as any, jasmine.createSpyObj('MatSnackBarService', ['error']));
    const delegalt = ['getPeriodNameById', 'getPeriodNamesByIds', 'getGeneratedPeriodsByPeriodId',
      'getGeneratedPeriodsByPeriodIds', 'getPeriodById', 'getSpecialPeriodType', 'getCurrentGeneratedPeriodByPeriodId',
      'isEasterPeriod', 'isChristmasPeriod'];
    const periodService = jasmine.createSpyObj('PeriodService', delegalt,
      {periods$: new BehaviorSubject<any[]>([]), generatedPeriods$: new BehaviorSubject<any[]>([])});
    for (const nev of delegalt) {
      periodService[nev].and.callFake((...args: any[]) => (valodi as any)[nev](...args));
    }

    await TestBed.configureTestingModule({
      imports: [ChurchCalendarComponent],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideTranslateService(),
        SpinnerService,
        {provide: PeriodService, useValue: periodService},
        {provide: MatSnackBarService, useValue: jasmine.createSpyObj('MatSnackBarService', ['error', 'success', 'warning'])},
        {provide: UserService, useValue: (() => {
          const spy = jasmine.createSpyObj('UserService', ['loadUser']);
          spy.loadUser.and.returnValue(of({uid: 0, name: '*vendeg*'}));
          return spy;
        })()},
        {provide: EditConfirmationService, useValue: jasmine.createSpyObj('EditConfirmationService', ['isConfirmed', 'confirm', 'getMessage'])},
      ],
    }).compileComponents();

    fixture = TestBed.createComponent(ChurchCalendarComponent);
    component = fixture.componentInstance;
    component.currentChurch = templom;
    component.masses = new Map();
    fixture.detectChanges();
    http = TestBed.inject(HttpTestingController);
    snackBar = TestBed.inject(MatSnackBarService) as jasmine.SpyObj<MatSnackBarService>;
  });

  /** Megnyitás, a felhasználó módosítása (vagy semmi), „Mentés". */
  function szerkeszt(honnan: string, mise: Mass, modositas: (esemeny: DialogEvent) => void = () => {}): void {
    component.masses.set(mise.id, mise);
    spyOn(component.dialog, 'open').and.callFake(((komponens: unknown, beallitas: {data: {event: DialogEvent}}) => {
      if (komponens === EventViewerDialogComponent) {
        return {afterClosed: () => of(DialogResponse.EVENT_VIEWER_EDIT_ALL)};
      }
      if (komponens === AddFullEventDialogComponent) {
        modositas(beallitas.data.event);
        return {afterClosed: () => of(DialogResponse.SAVE)};
      }
      return {afterClosed: () => of(undefined)};
    }) as any);

    if (honnan === LISTABOL) {
      component.openMassFromList(mise);
    } else {
      component.selectedMassId = mise.id;
      component.openEventViewerDialog();
    }
  }

  /** @return a javaslatcsomag javaslatai, ahogy a hálózatra mennek */
  function javaslatok(): any[] {
    component.onSendToApprove();
    const keres = http.expectOne(r => r.method === 'POST' && r.url.endsWith('suggestions/church/1'));
    return JSON.parse(keres.request.serializeBody() as string).suggestions;
  }

  for (const honnan of [LISTABOL, NAPTARBOL]) {
    describe(honnan, () => {
      for (const [nev, mise] of ESETEK) {
        it(`${nev}: nincs függő változás, és javaslat sem megy ki`, () => {
          szerkeszt(honnan, mise());

          expect(component.changes.size).toBe(0);
          expect(component.hasUnsavedChanges).toBeFalse();

          component.onSendToApprove();
          http.expectNone(r => r.url.endsWith('suggestions/church/1'));
          expect(snackBar.error).toHaveBeenCalledWith('Üres javaslatot nem lehet beküldeni.');
        });
      }
    });
  }

  describe('a valódi változás továbbra is kimegy', () => {

    it('csak a megjegyzés változik: a szabály nem kerül a javaslatba', () => {
      szerkeszt(LISTABOL, advent(), e => { e.comment = 'rorate, utána zsolozsma'; });

      expect(javaslatok()).toEqual([
        {periodId: 15, massId: 97874, massState: 'MODIFIED', changes: {comment: 'rorate, utána zsolozsma'}},
      ]);
    });

    it('új nap: a szabály a szerkesztő alakjában megy, az időszak végével', () => {
      szerkeszt(LISTABOL, advent(), e => { e.selectedDays = [...e.selectedDays, Day.SA]; });

      expect(javaslatok()).toEqual([
        {periodId: 15, massId: 97874, massState: 'MODIFIED', changes: {
          rrule: {dtstart: '2026-11-29T07:00:00', until: '2026-12-23T23:59', freq: 'weekly',
            byweekday: [Day.MO, Day.TU, Day.WE, Day.FR, Day.SA]},
        }},
      ]);
    });

    it('másik időszak: az until sem marad ki, mert a határ is más', () => {
      // a dialógus választója is az igazított végű időszakot adja
      const egeszEv = TestBed.inject(PeriodService).getCurrentGeneratedPeriodByPeriodId(10, new Date(2026, 5, 1));
      szerkeszt(LISTABOL, advent(), e => { e.period = egeszEv; });

      const [javaslat] = javaslatok();
      expect(javaslat.changes.periodId).toBe(10);
      expect(javaslat.changes.rrule.until).toBe('2026-12-31T23:59');
      expect(javaslat.changes.rrule.dtstart).toBe('2026-01-01T07:00:00');
    });
  });
});
