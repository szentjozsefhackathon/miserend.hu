import {SimpleChange} from '@angular/core';
import {ComponentFixture, fakeAsync, TestBed, tick} from '@angular/core/testing';
import {provideHttpClient} from '@angular/common/http';
import {provideHttpClientTesting} from '@angular/common/http/testing';
import {provideTranslateService} from '@ngx-translate/core';
import {BehaviorSubject, of, throwError} from 'rxjs';

import {ChurchCalendarComponent} from './church-calendar.component';
import {EventService} from '../../event.service';
import {PeriodService} from '../../services/period.service';
import {MatSnackBarService} from '../../services/mat-snack-bar.service';
import {UserService} from '../../services/user.service';
import {EditConfirmationService} from '../../services/edit-confirmation.service';
import {Church} from '../../model/church';
import {Mass} from '../../model/mass';
import {GeneratedPeriod} from '../../model/generated-period';
import {Rite} from '../../enum/rites';
import {MassUtil} from '../../util/mass-util';

const church = {id: 1, name: 'Teszt templom', rite: Rite.ROMAN_CATHOLIC, timeZone: 'Europe/Budapest', masses: []} as Church;

// A szabály szerint minden hétfőn 18:00, másfél óra.
const mass = {
  id: 7, churchId: 1, periodId: 10, title: 'Szentmise', startDate: '2026-01-05T18:00:00',
  duration: {hours: 1, minutes: 30},
  rrule: {freq: 'weekly', byweekday: ['MO'], dtstart: '2026-01-05T18:00:00', until: '2026-12-31'},
} as unknown as Mass;

const period: GeneratedPeriod = {
  id: 1, periodId: 10, name: 'Egész évben', weight: 1, startDate: '2026-01-01', endDate: '2027-01-01', color: '#123456',
};

describe('A naptár a szerver időpontjaival', () => {

  it('a napot a szerver adja, a címet, a színt és a hosszt a mise', () => {
    const rules = MassUtil.createCalendarEvents([mass], [period], [], [], new Map());

    const [event, ...rest] = MassUtil.createEventsFromStarts(rules, {7: ['2026-06-10T17:30'], 8: ['2026-06-11T08:00']});

    expect(rest).toEqual([]);
    expect(event).toEqual(jasmine.objectContaining(
      {start: '2026-06-10T17:30', end: '2026-06-10T19:00', title: 'Szentmise', color: '#123456'}));
    expect(event.extendedProps!['massId']).toBe(7);
  });

  it('hossz nélküli misének nincs vége', () => {
    const rules = MassUtil.createCalendarEvents([{...mass, duration: undefined}], [period], [], [], new Map());

    expect('end' in MassUtil.createEventsFromStarts(rules, {7: ['2026-06-10T17:30']})[0]).toBeFalse();
  });

  describe('a templomoldalon', () => {
    let fixture: ComponentFixture<ChurchCalendarComponent>;
    let component: ChurchCalendarComponent;
    let eventService: jasmine.SpyObj<EventService>;

    beforeEach(async () => {
      const periodService = jasmine.createSpyObj('PeriodService',
        ['getPeriodNameById', 'getGeneratedPeriodsByPeriodId', 'getPeriodById', 'isEasterPeriod', 'isChristmasPeriod', 'getSpecialPeriodType'],
        {periods$: new BehaviorSubject<any[]>([]), generatedPeriods$: new BehaviorSubject<any[]>([period])});
      eventService = jasmine.createSpyObj('EventService', ['getOccurrences', 'getLiturgicalDays']);
      eventService.getLiturgicalDays.and.returnValue(of({} as any));

      await TestBed.configureTestingModule({
        imports: [ChurchCalendarComponent],
        providers: [
          provideHttpClient(),
          provideHttpClientTesting(),
          provideTranslateService(),
          {provide: EventService, useValue: eventService},
          {provide: PeriodService, useValue: periodService},
          {provide: MatSnackBarService, useValue: jasmine.createSpyObj('MatSnackBarService', ['error', 'success'])},
          {provide: UserService, useValue: {loadUser: () => of({uid: 0, name: '*vendeg*'})}},
          {provide: EditConfirmationService, useValue: jasmine.createSpyObj('EditConfirmationService', ['isConfirmed', 'confirm', 'getMessage'])},
        ],
      }).compileComponents();
    });

    function open(serverDates: boolean, opened = church): string[] {
      fixture = TestBed.createComponent(ChurchCalendarComponent);
      component = fixture.componentInstance;
      component.currentChurch = opened;
      component.masses = new Map([[7, mass]]);
      component.serverDates = serverDates;
      component.ngOnChanges({currentChurch: new SimpleChange(undefined, opened, true)});
      fixture.detectChanges();
      component.calendarOptions!.initialDate = '2026-06-10';
      fixture.detectChanges();
      component.calendarComponent.getApi().gotoDate('2026-06-10');
      tick(10001);
      return starts();
    }

    const starts = () => component.calendarComponent.getApi().getEvents().map(event => event.startStr.slice(0, 16));

    it('a szerver napjait mutatja, és néhány hetet előre is elkér', fakeAsync(() => {
      eventService.getOccurrences.and.returnValue(of({7: ['2026-06-10T18:00', '2026-06-17T18:00']}));

      expect(open(true)).toContain('2026-06-10T18:00');
      const calls = eventService.getOccurrences.calls.count();
      component.next();

      expect(eventService.getOccurrences).toHaveBeenCalledWith(1, '2026-05-31', '2026-07-12');
      expect(starts()).toContain('2026-06-17T18:00');
      expect(eventService.getOccurrences.calls.count()).withContext('a következő hét már megvan').toBe(calls);
    }));

    it('a templommal érkezett heteket nem kéri le újra', fakeAsync(() => {
      const occurrences = {from: '2026-06-01', until: '2026-07-12', starts: {7: ['2026-06-10T18:00']}};

      expect(open(true, {...church, occurrences})).toEqual(['2026-06-10T18:00']);
      expect(eventService.getOccurrences.calls.allArgs().filter(([, from]) => from > '2026-05' && from < '2026-08')).toEqual([]);
    }));

    it('ha a szerver nem válaszol, a szabályból számol', fakeAsync(() => {
      eventService.getOccurrences.and.returnValue(throwError(() => new Error('500')));

      expect(open(true)).toEqual(['2026-06-08T18:00']);
    }));

    it('mentetlen módosításnál a böngésző számol', fakeAsync(() => {
      eventService.getOccurrences.and.returnValue(of({7: ['2026-06-10T18:00']}));
      open(true);

      component.changes.set(7, {...mass, title: 'Igeliturgia'});
      component.toggleCategory(component.categories[0]);
      component.toggleCategory(component.categories[0]);

      expect(starts()).toEqual(['2026-06-08T18:00']);
    }));

    it('a szerkesztő nem kéri a szerver napjait', fakeAsync(() => {
      expect(open(false)).toEqual(['2026-06-08T18:00']);
      expect(eventService.getOccurrences).not.toHaveBeenCalled();
    }));
  });
});
