import {ComponentFixture, fakeAsync, flush, TestBed} from '@angular/core/testing';
import {provideHttpClient} from '@angular/common/http';
import {provideHttpClientTesting} from '@angular/common/http/testing';
import {MATERIAL_ANIMATIONS} from '@angular/material/core';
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
import {Rite} from '../../enum/rites';
import {Day} from '../../enum/day';
import {DialogResponse} from '../../enum/dialog-response';

/**
 * #ISSUE: a több napos „hónap n. napja” mise változatlan mentése a naptárból, a valódi
 * szerkesztő dialógussal (MatDialog). Eddig a dialógus az első napot adta vissza, a naptár
 * ebből építette a szabályt: a 98231-es mise „első csütörtök és első péntek” szabályából
 * „első csütörtök” lett. A keresésben havonta egy alkalom tűnt el.
 */

const IDOSZAKOK = {
  periods: [
    {id: 8, name: 'Nyári időszámítás', weight: 5, startMonthDay: null, endMonthDay: null, startPeriodId: 3, endPeriodId: 4,
      allInclusive: false, multiDay: true, specialType: null, selectable: 1, color: '#FFD480'},
    {id: 10, name: 'Egész évben', weight: 1, startMonthDay: null, endMonthDay: null, startPeriodId: 1, endPeriodId: 2,
      allInclusive: true, multiDay: true, specialType: null, selectable: 1, color: '#807e7e'},
  ],
  generatedPeriods: [
    {id: 789, periodId: 8, name: 'Nyár', weight: 5, startDate: '2026-03-29', endDate: '2026-10-25', color: '#FFD480'},
    {id: 790, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2026-01-01', endDate: '2027-01-01', color: '#CCCCCC'},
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

const MISEK: [string, () => Mass][] = [
  ['első csütörtök és első péntek', () => szerverrol({
    id: 98231, periodId: 10, startDate: '2026-01-01T18:00:00',
    rrule: {freq: 'monthly', until: '2026-12-31T23:59:59', dtstart: '2026-01-01T18:00:00', bysetpos: 1,
      byweekday: [Day.TH, Day.FR]} as any,
  })],
  ['első péntek és első szombat, kizárt időszakokkal', () => szerverrol({
    id: 122357, periodId: 8, startDate: '2026-03-29T18:00:00', experiod: [15, 17],
    rrule: {freq: 'monthly', until: '2026-10-25T23:59:59', dtstart: '2026-03-29T18:00:00', bysetpos: 1,
      byweekday: [Day.FR, Day.SA]} as any,
  })],
];

describe('a több napos „hónap n. napja” mise változatlan mentése (#ISSUE)', () => {

  let fixture: ComponentFixture<ChurchCalendarComponent>;
  let component: ChurchCalendarComponent;

  beforeEach(async () => {
    // A valódi PeriodService a szerver válaszával; a naptár kirajzolását nem kérem tőle.
    const valodi = new PeriodService({get: () => of(IDOSZAKOK)} as any, jasmine.createSpyObj('MatSnackBarService', ['error']));
    const delegalt = ['getPeriodNameById', 'getPeriodNamesByIds', 'getGeneratedPeriodsByPeriodId',
      'getGeneratedPeriodsByPeriodIds', 'getPeriodById', 'getSpecialPeriodType', 'getCurrentGeneratedPeriodByPeriodId',
      'getSelectableGeneratedPeriodsByDate', 'isEasterPeriod', 'isChristmasPeriod'];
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
        {provide: MATERIAL_ANIMATIONS, useValue: {animationsDisabled: true}},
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
  });

  afterEach(() => {
    component.dialog.closeAll();
  });

  /** Megnyitás a listából vagy a naptárból, majd „Mentés” a valódi dialógusban, változtatás nélkül. */
  function mentesValtozatlanul(honnan: 'lista' | 'naptar', mise: Mass): void {
    component.masses.set(mise.id, mise);
    const eredeti = component.dialog.open.bind(component.dialog);
    spyOn(component.dialog, 'open').and.callFake(((komponens: any, beallitas: any) =>
      komponens === EventViewerDialogComponent
        ? {afterClosed: () => of(DialogResponse.EVENT_VIEWER_EDIT_ALL)}
        : eredeti(komponens, beallitas)) as any);

    if (honnan === 'lista') {
      component.openMassFromList(mise);
    } else {
      component.selectedMassId = mise.id;
      component.openEventViewerDialog();
    }

    const megnyitott = component.dialog.openDialogs;
    expect(megnyitott.length).toBe(1);
    const dialogus = megnyitott[0].componentInstance as AddFullEventDialogComponent;
    expect(dialogus).toEqual(jasmine.any(AddFullEventDialogComponent));
    dialogus.onSave();
    flush();
  }

  for (const honnan of ['lista', 'naptar'] as const) {
    for (const [nev, mise] of MISEK) {
      it(`${nev} (${honnan}): a mentett napok megmaradnak`, fakeAsync(() => {
        const tarolt = mise();

        mentesValtozatlanul(honnan, mise());

        // A #1027/#1034 javítása nélkül a változatlan mentésből más mezők miatt is lesz függő
        // változás. A napoknak akkor is meg kell maradniuk.
        const valtozas = component.changes.get(tarolt.id);
        expect(valtozas?.rrule?.byweekday ?? tarolt.rrule!.byweekday).toEqual(tarolt.rrule!.byweekday);
        expect(valtozas?.rrule?.bysetpos ?? tarolt.rrule!.bysetpos).toBe(tarolt.rrule!.bysetpos);
      }));
    }
  }
});
